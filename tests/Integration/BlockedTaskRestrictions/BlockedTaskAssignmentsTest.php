<?php

namespace App\Tests\Integration\BlockedTaskRestrictions;

use App\Domain\Task\Exception\BlockedTaskAssignmentChangeException;
use App\Domain\Task\Exception\BlockedTaskStatusChangeException;
use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Task\TaskAssignments;
use App\Service\Task\TaskStatusTransition;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 043: the assignment and status use cases refuse to change a blocked task.
 *
 * Contract:
 * - App\Service\Task\TaskAssignments::assignSelf() / unassign() throw
 *   App\Domain\Task\Exception\BlockedTaskAssignmentChangeException (a \DomainException) when the
 *   task is blocked and the call would ACTUALLY change the assignees; nothing is written and the
 *   given Task reflects the committed assignees. Calls without actual change (already assigned,
 *   not assigned) stay no-ops, blocked or not.
 * - The blocking is read under the task lock, on committed data: a task blocked behind the ORM's
 *   back after it was loaded is refused too.
 * - TaskStatusTransition keeps refusing any status change (BlockedTaskStatusChangeException).
 * - Once unblocked (and flushed), both use cases work again.
 */
final class BlockedTaskAssignmentsTest extends KernelTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private string $suffix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testAssigningOneselfToABlockedTaskIsRefused(): void
    {
        [$alice, $bob] = $this->developers('alice', 'bob');
        $task = $this->persistBlockedTask($alice, [$alice]);

        try {
            $this->assignments()->assignSelf($task, $bob);
            self::fail('A blocked task must refuse a new assignee.');
        } catch (BlockedTaskAssignmentChangeException $e) {
            self::assertInstanceOf(\DomainException::class, $e);
        }

        self::assertSame([$alice->getId()], $this->storedAssigneeIds($task));
        self::assertSame([$alice->getId()], $this->assigneeIds($task));
    }

    public function testRemovingAnAssigneeOfABlockedTaskIsRefused(): void
    {
        [$alice, $bob] = $this->developers('alice', 'bob');
        $task = $this->persistBlockedTask($alice, [$alice, $bob]);

        $this->expectException(BlockedTaskAssignmentChangeException::class);

        try {
            $this->assignments()->unassign($task, $alice, $bob);
        } finally {
            self::assertSame([$alice->getId(), $bob->getId()], $this->storedAssigneeIds($task));
        }
    }

    public function testCallsWithoutActualChangeStayNoOps(): void
    {
        [$alice, $bob] = $this->developers('alice', 'bob');
        $task = $this->persistBlockedTask($alice, [$alice]);

        $this->assignments()->assignSelf($task, $alice);
        $this->assignments()->unassign($task, $bob, $alice);

        self::assertSame([$alice->getId()], $this->storedAssigneeIds($task));
        self::assertTrue($task->isBlocked());
    }

    public function testABlockingCommittedAfterTheTaskWasLoadedIsSeen(): void
    {
        [$alice, $bob] = $this->developers('alice', 'bob');
        $task = $this->persistTask($alice, [$alice]);
        $this->connection->insert('blockage', [
            'task_id' => $task->getId(),
            'blocked_by_id' => $alice->getId(),
            'comment' => 'Blocked elsewhere',
            'blocked_at' => '2026-01-01 00:00:00+00',
        ]);
        $this->connection->update('task', ['blocked' => true], ['id' => $task->getId()]);

        $this->expectException(BlockedTaskAssignmentChangeException::class);

        try {
            $this->assignments()->assignSelf($task, $bob);
        } finally {
            self::assertSame([$alice->getId()], $this->storedAssigneeIds($task));
        }
    }

    public function testTheStatusOfABlockedTaskCannotChange(): void
    {
        [$alice] = $this->developers('alice');
        $task = $this->persistBlockedTask($alice, []);

        $this->expectException(BlockedTaskStatusChangeException::class);

        try {
            $this->transitions()->transition($task, TaskStatus::InProgress, $alice);
        } finally {
            self::assertSame('todo', $this->connection->fetchOne('SELECT status FROM task WHERE id = ?', [$task->getId()]));
            self::assertSame([], $this->storedAssigneeIds($task), 'No auto-assignment on a blocked task.');
        }
    }

    public function testAssigneesAndStatusChangeAgainOnceUnblocked(): void
    {
        [$alice, $bob] = $this->developers('alice', 'bob');
        $task = $this->persistBlockedTask($alice, [$alice]);
        $task->unblock($alice);
        $this->entityManager->flush();
        // TASK 119: only a task of an active sprint changes status.
        $sprint = new Sprint($task->getTeam(), 1, 'Sprint '.$this->suffix);
        $this->entityManager->persist($sprint);
        $this->entityManager->flush();
        $this->entityManager->persist(SprintOccurrence::planned($sprint, $task, null));
        $this->entityManager->flush();

        $this->assignments()->assignSelf($task, $bob);
        $this->assignments()->unassign($task, $alice, $bob);
        $this->transitions()->transition($task, TaskStatus::InProgress, $bob);

        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
        self::assertSame(TaskStatus::InProgress, $task->getStatus());
    }

    // ---------------------------------------------------------------- helpers

    private function assignments(): TaskAssignments
    {
        return self::getContainer()->get(TaskAssignments::class);
    }

    private function transitions(): TaskStatusTransition
    {
        return self::getContainer()->get(TaskStatusTransition::class);
    }

    /**
     * @param list<Developer> $assignees
     */
    private function persistBlockedTask(Developer $creator, array $assignees): Task
    {
        $task = $this->persistTask($creator, $assignees);
        $task->block($creator, 'Waiting for the API');
        $this->entityManager->flush();

        return $task;
    }

    /**
     * @param list<Developer> $assignees
     */
    private function persistTask(Developer $creator, array $assignees): Task
    {
        $team = new Team('Core '.$this->suffix);
        $type = new TaskType('Feature '.$this->suffix);
        $project = new Project('Blocked '.$this->suffix);
        $task = new Task('Blocked task', $project, $team, $type, $creator);
        foreach ([$team, $type, $project, new TeamTaskType($team, $type), $task] as $entity) {
            $this->entityManager->persist($entity);
        }
        foreach ($assignees as $assignee) {
            $task->assign($assignee);
        }
        $this->entityManager->flush();

        return $task;
    }

    /**
     * @return list<Developer>
     */
    private function developers(string ...$names): array
    {
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);

        return array_map(
            fn (string $name): Developer => $registration->register($name.'.'.$this->suffix.'@example.com', ucfirst($name), self::PASSWORD),
            array_values($names),
        );
    }

    /**
     * @return list<int|null>
     */
    private function assigneeIds(Task $task): array
    {
        return array_map(static fn (Developer $developer): ?int => $developer->getId(), $task->getAssignees());
    }

    /**
     * @return list<int>
     */
    private function storedAssigneeIds(Task $task): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT developer_id FROM task_assignment WHERE task_id = ? ORDER BY assigned_at, id',
            [$task->getId()],
        ));
    }
}
