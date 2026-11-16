<?php

namespace App\Tests\Integration\BusinessRules;

use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Domain\Task\TaskStatus;
use App\Domain\Task\UnblockAssignment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Task\McpTaskStart;
use App\Service\Task\TaskAssignments;
use App\Service\Task\TaskStatusTransition;
use App\Service\Task\TaskUnblocking;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 073: a deactivated actor is refused (InactiveDeveloperException, added in TASK 033).
 *
 * The check is centralized in App\Service\Task\TaskAssignments; every use case that makes the
 * actor take or change an assignment goes through it:
 * - TaskAssignments::assignSelf() / unassign() with a deactivated actor;
 * - TaskStatusTransition::transition() To do -> In progress on a task without assignee
 *   (auto-assignment of the actor);
 * - TaskUnblocking::unblock() by a deactivated non-assignee (AssignSelf / ReplaceFirst);
 * - McpTaskStart::start() on a task without assignee (MCP, through TaskStatusTransition).
 *
 * A refusal changes nothing: assignments, status and blocking stay as committed. The API cannot
 * normally reach it (deactivated sessions are invalidated), hence service-level tests.
 */
final class InactiveDeveloperTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private string $suffix;
    private Team $team;
    private TaskType $type;
    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->suffix = bin2hex(random_bytes(4));

        $this->team = new Team('Inactive '.$this->suffix);
        $this->type = new TaskType('Inactive type '.$this->suffix);
        $this->project = new Project('Inactive project '.$this->suffix);
        foreach ([$this->team, $this->type, $this->project, new TeamTaskType($this->team, $this->type)] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
    }

    // ---------------------------------------------------------------- TaskAssignments

    public function testADeactivatedDeveloperCannotAssignHimself(): void
    {
        $creator = $this->developer('creator');
        $bob = $this->developer('bob', active: false);
        $task = $this->task($creator);

        try {
            $this->assignments()->assignSelf($task, $bob);
            self::fail('InactiveDeveloperException expected.');
        } catch (InactiveDeveloperException) {
        }

        self::assertSame([], $this->storedAssigneeIds($task));
    }

    public function testADeactivatedDeveloperAlreadyAssignedIsStillRefused(): void
    {
        $creator = $this->developer('creator');
        $bob = $this->developer('bob');
        $task = $this->task($creator, [$bob]);
        $this->deactivate($bob);

        $this->expectException(InactiveDeveloperException::class);

        $this->assignments()->assignSelf($task, $bob);
    }

    public function testADeactivatedDeveloperCannotRemoveAnAssignee(): void
    {
        $creator = $this->developer('creator');
        $bob = $this->developer('bob');
        $carol = $this->developer('carol', active: false);
        $task = $this->task($creator, [$bob]);

        try {
            $this->assignments()->unassign($task, $bob, $carol);
            self::fail('InactiveDeveloperException expected.');
        } catch (InactiveDeveloperException) {
        }

        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
    }

    public function testADeactivatedDeveloperCannotRemoveHimself(): void
    {
        $creator = $this->developer('creator');
        $bob = $this->developer('bob');
        $task = $this->task($creator, [$bob]);
        $this->deactivate($bob);

        try {
            $this->assignments()->unassign($task, $bob, $bob);
            self::fail('InactiveDeveloperException expected.');
        } catch (InactiveDeveloperException) {
        }

        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
    }

    public function testAReactivatedDeveloperCanAssignHimselfAgain(): void
    {
        $creator = $this->developer('creator');
        $bob = $this->developer('bob', active: false);
        $task = $this->task($creator);
        $bob->activate();
        $this->entityManager->flush();

        $this->assignments()->assignSelf($task, $bob);

        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
    }

    // ---------------------------------------------------------------- status transition

    public function testADeactivatedDeveloperCannotStartAnUnassignedTask(): void
    {
        $creator = $this->developer('creator');
        $bob = $this->developer('bob', active: false);
        $task = $this->task($creator, inActiveSprint: true);

        try {
            $this->transition()->transition($task, TaskStatus::InProgress, $bob);
            self::fail('InactiveDeveloperException expected.');
        } catch (InactiveDeveloperException) {
        }

        self::assertSame('todo', $this->storedStatus($task));
        self::assertSame([], $this->storedAssigneeIds($task));
        self::assertFalse($this->connection->isTransactionActive());
    }

    // ---------------------------------------------------------------- unblocking

    public function testADeactivatedNonAssigneeCannotUnblockByAssigningHimself(): void
    {
        $creator = $this->developer('creator');
        $bob = $this->developer('bob');
        $carol = $this->developer('carol', active: false);
        $task = $this->task($creator, [$bob], blocked: true);

        try {
            $this->unblocking()->unblock($task, $carol, UnblockAssignment::AssignSelf);
            self::fail('InactiveDeveloperException expected.');
        } catch (InactiveDeveloperException) {
        }

        self::assertTrue($this->storedBlocked($task));
        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
        self::assertSame(0, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM blockage WHERE task_id = ? AND unblocked_at IS NOT NULL',
            [$task->getId()],
        ));
    }

    public function testADeactivatedNonAssigneeCannotUnblockByReplacingTheFirstAssignee(): void
    {
        $creator = $this->developer('creator');
        $bob = $this->developer('bob');
        $dave = $this->developer('dave');
        $carol = $this->developer('carol', active: false);
        $task = $this->task($creator, [$bob, $dave], blocked: true);

        try {
            $this->unblocking()->unblock($task, $carol, UnblockAssignment::ReplaceFirst);
            self::fail('InactiveDeveloperException expected.');
        } catch (InactiveDeveloperException) {
        }

        self::assertTrue($this->storedBlocked($task));
        self::assertSame([$bob->getId(), $dave->getId()], $this->storedAssigneeIds($task));
    }

    // ---------------------------------------------------------------- MCP

    public function testTheMcpRefusesADeactivatedDeveloperStartingAnUnassignedTask(): void
    {
        $creator = $this->developer('creator');
        $bob = $this->developer('bob', active: false);
        // TASK 179: only a member of the team starts a task; membership is not what is tested here.
        $this->team->addMember($bob);
        $this->entityManager->flush();
        $task = $this->task($creator, inActiveSprint: true);

        try {
            $this->mcpStart()->start((int) $task->getId(), $bob);
            self::fail('InactiveDeveloperException expected.');
        } catch (InactiveDeveloperException) {
        }

        self::assertSame('todo', $this->storedStatus($task));
        self::assertSame([], $this->storedAssigneeIds($task));
    }

    // ---------------------------------------------------------------- helpers

    private function developer(string $name, bool $active = true): Developer
    {
        $developer = new Developer($name.'.'.$this->suffix.'@example.com', ucfirst($name));
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        if (!$active) {
            $developer->deactivate();
        }
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    private function deactivate(Developer $developer): void
    {
        $developer->deactivate();
        $this->entityManager->flush();
    }

    /**
     * A To do backlog task with the given assignees (in that order), blocked by the creator if asked.
     * With $inActiveSprint, the task is planned in a new active sprint of the team instead (TASK
     * 119: only such a task changes status, so the inactive actor is reached).
     *
     * @param list<Developer> $assignees
     */
    private function task(Developer $creator, array $assignees = [], bool $blocked = false, bool $inActiveSprint = false): Task
    {
        $task = new Task('Inactive actor '.$this->suffix, $this->project, $this->team, $this->type, $creator);
        $this->entityManager->persist($task);
        $this->entityManager->flush();
        if ($inActiveSprint) {
            $sprint = new Sprint($this->team, 1, 'Sprint '.$this->suffix);
            $this->entityManager->persist($sprint);
            $this->entityManager->flush();
            $this->entityManager->persist(SprintOccurrence::planned($sprint, $task, null));
            $this->entityManager->flush();
        }
        foreach ($assignees as $assignee) {
            $this->assignments()->assignSelf($task, $assignee);
        }
        if ($blocked) {
            $task->block($creator, 'Waiting for the vendor');
            $this->entityManager->flush();
        }

        return $task;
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

    private function storedStatus(Task $task): string
    {
        return (string) $this->connection->fetchOne('SELECT status FROM task WHERE id = ?', [$task->getId()]);
    }

    private function storedBlocked(Task $task): bool
    {
        return (bool) $this->connection->fetchOne('SELECT blocked FROM task WHERE id = ?', [$task->getId()]);
    }

    private function assignments(): TaskAssignments
    {
        return self::getContainer()->get(TaskAssignments::class);
    }

    private function transition(): TaskStatusTransition
    {
        return self::getContainer()->get(TaskStatusTransition::class);
    }

    private function unblocking(): TaskUnblocking
    {
        return self::getContainer()->get(TaskUnblocking::class);
    }

    private function mcpStart(): McpTaskStart
    {
        return self::getContainer()->get(McpTaskStart::class);
    }
}
