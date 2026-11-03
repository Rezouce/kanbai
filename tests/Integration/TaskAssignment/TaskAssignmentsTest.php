<?php

namespace App\Tests\Integration\TaskAssignment;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\AccountActivation;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Task\ReadyForWork;
use App\Service\Task\TaskAssignments;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 033: task assignments through the use case.
 *
 * Contract:
 * - App\Service\Task\TaskAssignments (autowired service), every operation flushes:
 *   - assignSelf(Task $task, Developer $actor): void
 *     the actor adds HIMSELF as assignee, appended at the end of the assignment order;
 *     idempotent (already assigned: the original assignment is kept, no duplicate row).
 *     There is deliberately no operation assigning someone else.
 *   - unassign(Task $task, Developer $assignee, Developer $actor): void
 *     any developer removes any assignee (himself, another one, a deactivated one);
 *     no-op when $assignee is not assigned.
 * - Several assignees per task, in assignment order; removed then re-added = last.
 * - Neither operation changes the approvals (count, approvers, Ready for work) nor the status.
 *   Allowed for backlog tasks and for tasks in an active sprint.
 * - Deactivating a developer keeps his assignments.
 * - Concurrency: the service locks the task row and works on the assignments as committed
 *   under that lock, whatever the caller already loaded (an assignment committed by a
 *   concurrent request after the task was read is neither lost nor duplicated, and the
 *   given Task reflects it after the call, since the controller renders that instance).
 *   Simulated here with a task whose assignments were loaded before a row was inserted
 *   behind the ORM's back.
 */
final class TaskAssignmentsTest extends KernelTestCase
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

    // ---------------------------------------------------------------- self-assignment

    public function testADeveloperAssignsHimself(): void
    {
        [$alice, $bob] = $this->developers('alice', 'bob');
        $task = $this->persistTask($alice);

        $this->service()->assignSelf($task, $bob);

        self::assertSame([$bob->getId()], $this->assigneeIds($task));
        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
    }

    public function testTheCreatorCanAssignHimself(): void
    {
        [$alice] = $this->developers('alice');
        $task = $this->persistTask($alice);

        $this->service()->assignSelf($task, $alice);

        self::assertSame([$alice->getId()], $this->storedAssigneeIds($task));
    }

    public function testSeveralDevelopersAreKeptInAssignmentOrder(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->persistTask($alice);

        $this->service()->assignSelf($task, $carol);
        $this->service()->assignSelf($task, $alice);
        $this->service()->assignSelf($task, $bob);

        $expected = [$carol->getId(), $alice->getId(), $bob->getId()];
        self::assertSame($expected, $this->assigneeIds($task));
        self::assertSame($expected, $this->storedAssigneeIds($task));
        self::assertSame($expected, $this->assigneeIds($this->reloaded($task)));
    }

    public function testAssigningHimselfAgainIsIdempotent(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->persistTask($alice);
        $this->service()->assignSelf($task, $bob);
        $this->service()->assignSelf($task, $carol);
        $original = $this->connection->fetchAssociative(
            'SELECT id, assigned_at FROM task_assignment WHERE task_id = ? AND developer_id = ?',
            [$task->getId(), $bob->getId()],
        );

        $this->service()->assignSelf($task, $bob);

        self::assertSame([$bob->getId(), $carol->getId()], $this->storedAssigneeIds($task));
        self::assertSame($original, $this->connection->fetchAssociative(
            'SELECT id, assigned_at FROM task_assignment WHERE task_id = ? AND developer_id = ?',
            [$task->getId(), $bob->getId()],
        ));
    }

    // ---------------------------------------------------------------- removal

    public function testADeveloperRemovesAnotherAssignee(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->persistTask($alice);
        $this->service()->assignSelf($task, $bob);
        $this->service()->assignSelf($task, $carol);

        $this->service()->unassign($task, $bob, $alice);

        self::assertSame([$carol->getId()], $this->assigneeIds($task));
        self::assertSame([$carol->getId()], $this->storedAssigneeIds($task));
    }

    public function testADeveloperRemovesHimself(): void
    {
        [$alice, $bob] = $this->developers('alice', 'bob');
        $task = $this->persistTask($alice);
        $this->service()->assignSelf($task, $bob);

        $this->service()->unassign($task, $bob, $bob);

        self::assertSame([], $this->storedAssigneeIds($task));
    }

    public function testRemovingADeveloperWhoIsNotAssignedIsANoOp(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->persistTask($alice);
        $this->service()->assignSelf($task, $carol);

        $this->service()->unassign($task, $bob, $alice);

        self::assertSame([$carol->getId()], $this->storedAssigneeIds($task));
    }

    public function testARemovedDeveloperWhoAssignsHimselfAgainComesLast(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->persistTask($alice);
        $this->service()->assignSelf($task, $bob);
        $this->service()->assignSelf($task, $carol);

        // Same Task instance for both calls: each one is flushed on its own.
        $this->service()->unassign($task, $bob, $alice);
        $this->service()->assignSelf($task, $bob);

        $expected = [$carol->getId(), $bob->getId()];
        self::assertSame($expected, $this->assigneeIds($task));
        self::assertSame($expected, $this->storedAssigneeIds($task));
        self::assertSame($expected, $this->assigneeIds($this->reloaded($task)));
    }

    // ---------------------------------------------------------------- deactivated developers

    public function testDeactivationKeepsTheAssignments(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->persistTask($alice);
        $this->service()->assignSelf($task, $bob);
        $this->service()->assignSelf($task, $carol);

        $this->activation()->deactivate($bob, $alice);

        $expected = [$bob->getId(), $carol->getId()];
        self::assertSame($expected, $this->storedAssigneeIds($task));
        $reloaded = $this->reloaded($task);
        self::assertSame($expected, $this->assigneeIds($reloaded));
        self::assertFalse($reloaded->getAssignees()[0]->isActive());
    }

    public function testADeactivatedAssigneeCanBeRemoved(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->persistTask($alice);
        $this->service()->assignSelf($task, $bob);
        $this->service()->assignSelf($task, $carol);
        $this->activation()->deactivate($bob, $alice);

        $this->service()->unassign($task, $bob, $carol);

        self::assertSame([$carol->getId()], $this->storedAssigneeIds($task));
    }

    // ---------------------------------------------------------------- independence from approvals and status

    public function testAssignmentsChangeNeitherTheApprovalsNorTheStatus(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->persistTask($alice, requiredApprovals: 1);
        $task->approve($bob);
        $this->entityManager->flush();
        self::assertTrue($this->readyForWork()->isReady($task));

        $this->service()->assignSelf($task, $carol);
        $this->service()->assignSelf($task, $bob);
        $this->assertApprovalsAndStatusUnchanged($task, $bob);

        $this->service()->unassign($task, $bob, $carol);
        $this->assertApprovalsAndStatusUnchanged($task, $bob);
        self::assertSame([$carol->getId()], $this->storedAssigneeIds($task));
    }

    public function testATaskInAnActiveSprintCanBeAssigned(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->persistTask($alice);
        $this->putInActiveSprint($task);

        $this->service()->assignSelf($task, $bob);
        $this->service()->assignSelf($task, $carol);
        $this->service()->unassign($task, $bob, $carol);

        self::assertSame([$carol->getId()], $this->storedAssigneeIds($task));
        self::assertSame(TaskStatus::ToDo, $this->reloaded($task)->getStatus());
    }

    // ---------------------------------------------------------------- concurrency

    public function testAConcurrentSelfAssignmentIsNotLost(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->staleTask($alice, concurrentlyAssigned: $bob);

        $this->service()->assignSelf($task, $carol);

        $expected = [$bob->getId(), $carol->getId()];
        self::assertSame($expected, $this->assigneeIds($task));
        self::assertSame($expected, $this->storedAssigneeIds($task));
    }

    public function testAConcurrentSelfAssignmentOfTheSameDeveloperIsNotDuplicated(): void
    {
        [$alice, $bob] = $this->developers('alice', 'bob');
        $task = $this->staleTask($alice, concurrentlyAssigned: $bob);

        $this->service()->assignSelf($task, $bob);

        self::assertSame([$bob->getId()], $this->assigneeIds($task));
        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
    }

    public function testAConcurrentlyAddedAssigneeCanBeRemoved(): void
    {
        [$alice, $bob, $carol] = $this->developers('alice', 'bob', 'carol');
        $task = $this->staleTask($alice, concurrentlyAssigned: $bob);

        $this->service()->unassign($task, $bob, $carol);

        self::assertSame([], $this->assigneeIds($task));
        self::assertSame([], $this->storedAssigneeIds($task));
    }

    // ---------------------------------------------------------------- helpers

    private function assertApprovalsAndStatusUnchanged(Task $task, Developer $approver): void
    {
        self::assertSame(1, $task->countApprovals());
        self::assertTrue($this->readyForWork()->isReady($task));
        self::assertSame(TaskStatus::ToDo, $task->getStatus());
        self::assertSame(
            [$approver->getId()],
            array_map('intval', $this->connection->fetchFirstColumn('SELECT developer_id FROM approval WHERE task_id = ?', [$task->getId()])),
        );
        self::assertSame('todo', $this->connection->fetchOne('SELECT status FROM task WHERE id = ?', [$task->getId()]));
    }

    /**
     * A managed task whose (empty) assignments are already loaded, then $concurrentlyAssigned
     * assigned by "another request" (a row inserted directly, unknown to the ORM).
     */
    private function staleTask(Developer $creator, Developer $concurrentlyAssigned): Task
    {
        $task = $this->persistTask($creator);
        $this->entityManager->clear();
        $task = $this->entityManager->find(Task::class, $task->getId());
        self::assertNotNull($task);
        self::assertSame([], $task->getAssignees());

        $this->connection->insert('task_assignment', [
            'task_id' => $task->getId(),
            'developer_id' => $concurrentlyAssigned->getId(),
            'assigned_at' => '2020-01-01 00:00:00.000000+00',
        ]);

        return $task;
    }

    private function putInActiveSprint(Task $task): void
    {
        $sprint = new Sprint($task->getTeam(), 1, 'Sprint 1');
        $this->entityManager->persist($sprint);
        $this->entityManager->persist(SprintOccurrence::planned($sprint, $task, null));
        $this->entityManager->flush();
        self::assertTrue($sprint->isActive());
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

    /**
     * Managed developers registered with "<name>@example.com" and the capitalized name.
     *
     * @return list<Developer>
     */
    private function developers(string ...$names): array
    {
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);
        $ids = [];
        foreach ($names as $name) {
            $ids[] = $registration->register($name.'@example.com', ucfirst($name), self::PASSWORD)->getId();
        }

        return array_map(function (?int $id): Developer {
            $developer = $this->entityManager->find(Developer::class, $id);
            self::assertNotNull($developer);

            return $developer;
        }, $ids);
    }

    /** A backlog task of $creator in a new team, type (associated) and project. */
    private function persistTask(Developer $creator, int $requiredApprovals = 0): Task
    {
        $team = new Team('Core '.$this->suffix);
        $type = new TaskType('Feature '.$this->suffix);
        $project = new Project('Assignments '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $task = new Task('Assign me', $project, $team, $type, $creator);
        foreach ([$team, $type, $project, $association, $task] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        return $task;
    }

    private function reloaded(Task $task): Task
    {
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Task::class, $task->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function service(): TaskAssignments
    {
        return self::getContainer()->get(TaskAssignments::class);
    }

    private function activation(): AccountActivation
    {
        return self::getContainer()->get(AccountActivation::class);
    }

    private function readyForWork(): ReadyForWork
    {
        return self::getContainer()->get(ReadyForWork::class);
    }
}
