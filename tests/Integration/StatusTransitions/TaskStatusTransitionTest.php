<?php

namespace App\Tests\Integration\StatusTransitions;

use App\Domain\Task\Exception\BlockedTaskStatusChangeException;
use App\Domain\Task\Exception\InvalidStatusTransitionException;
use App\Domain\Task\Exception\ReopeningOutsideActiveSprintException;
use App\Domain\Task\Exception\StatusTransitionOutsideActiveSprintException;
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
use App\Service\Task\TaskStatusTransition;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 040: task status transitions through the use case.
 *
 * Contract:
 * - App\Service\Task\TaskStatusTransition (autowired service), one operation:
 *   transition(Task $task, TaskStatus $target, Developer $actor): void
 *   Any developer may move any task. Refusals throw, and then nothing is changed.
 *   Checks, in this order:
 *   1. the task is blocked (any status change refused):
 *      App\Domain\Task\Exception\BlockedTaskStatusChangeException
 *   2. the pair (current, target) is not one of the allowed transitions, including a status to
 *      itself: App\Domain\Task\Exception\InvalidStatusTransitionException
 *      Allowed: todo -> in_progress, in_progress -> todo, in_progress -> done,
 *      done -> in_progress and done -> todo (the last two only in 3).
 *   3. Done -> any status while the task does not take part in an active sprint (closed sprint
 *      or no sprint at all): App\Domain\Task\Exception\ReopeningOutsideActiveSprintException
 *   4. TASK 119 (product rule to validate): any other status change while the task does not take
 *      part in an active sprint (backlog, or closed sprints only):
 *      App\Domain\Task\Exception\StatusTransitionOutsideActiveSprintException (a
 *      \DomainException, public const CODE = 'status_transition_outside_active_sprint').
 *   Auto-assignment: on todo -> in_progress, when the task has no assignee, the actor is
 *   assigned (through App\Service\Task\TaskAssignments::assignSelf, appended last). With
 *   assignees already, nothing changes. No other transition assigns anybody.
 * - Blocking, approvals and sprint membership are not changed by a transition.
 *
 * Status is read from the table after each call (a refusal may leave the EntityManager closed).
 */
final class TaskStatusTransitionTest extends KernelTestCase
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

    // ---------------------------------------------------------------- transition matrix

    /**
     * Every pair of statuses, in an active sprint, unblocked. The third element is the expected
     * refusal (null: allowed).
     *
     * @return iterable<string, array{string, string, class-string|null}>
     */
    public static function transitions(): iterable
    {
        yield 'todo to in_progress' => ['todo', 'in_progress', null];
        yield 'in_progress to todo' => ['in_progress', 'todo', null];
        yield 'in_progress to done' => ['in_progress', 'done', null];
        yield 'done to in_progress in an active sprint' => ['done', 'in_progress', null];
        yield 'done to todo in an active sprint' => ['done', 'todo', null];

        yield 'todo to done' => ['todo', 'done', InvalidStatusTransitionException::class];
        yield 'todo to todo' => ['todo', 'todo', InvalidStatusTransitionException::class];
        yield 'in_progress to in_progress' => ['in_progress', 'in_progress', InvalidStatusTransitionException::class];
        yield 'done to done' => ['done', 'done', InvalidStatusTransitionException::class];
    }

    /**
     * @param class-string|null $refusal
     */
    #[DataProvider('transitions')]
    public function testTransitionsInAnActiveSprint(string $from, string $to, ?string $refusal): void
    {
        $alice = $this->developer('alice');
        $bob = $this->developer('bob');
        $task = $this->persistTask($alice, $from, sprints: ['active'], assignees: [$alice]);

        if (null !== $refusal) {
            self::expectException($refusal);
        }

        $this->service()->transition($task, TaskStatus::from($to), $bob);

        if (null !== $refusal) {
            self::fail('The transition should have been refused.');
        }
        self::assertSame($to, $this->storedStatus($task));
        self::assertSame([$alice->getId()], $this->storedAssigneeIds($task));
    }

    /**
     * Refused transitions change nothing, and do not assign the actor.
     *
     * @param class-string $refusal
     */
    #[DataProvider('refusedTransitionsWithoutAssignees')]
    public function testARefusedTransitionChangesNothingAndAssignsNobody(string $from, string $to, string $refusal): void
    {
        $alice = $this->developer('alice');
        $bob = $this->developer('bob');
        $task = $this->persistTask($alice, $from, sprints: ['active']);
        self::expectException($refusal);

        try {
            $this->service()->transition($task, TaskStatus::from($to), $bob);
        } finally {
            self::assertSame($from, $this->storedStatus($task));
            self::assertSame([], $this->storedAssigneeIds($task));
        }
    }

    /**
     * @return iterable<string, array{string, string, class-string}>
     */
    public static function refusedTransitionsWithoutAssignees(): iterable
    {
        yield 'todo to done' => ['todo', 'done', InvalidStatusTransitionException::class];
        yield 'todo to todo' => ['todo', 'todo', InvalidStatusTransitionException::class];
        yield 'in_progress to in_progress' => ['in_progress', 'in_progress', InvalidStatusTransitionException::class];
        yield 'done to done' => ['done', 'done', InvalidStatusTransitionException::class];
    }

    // ---------------------------------------------------------------- reopening Done

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function reopeningOutsideAnActiveSprint(): iterable
    {
        yield 'done in a closed sprint to in_progress' => [['closed'], 'in_progress'];
        yield 'done in a closed sprint to todo' => [['closed'], 'todo'];
        yield 'done outside any sprint to in_progress' => [[], 'in_progress'];
        yield 'done outside any sprint to todo' => [[], 'todo'];
    }

    /**
     * @param list<string> $sprints
     */
    #[DataProvider('reopeningOutsideAnActiveSprint')]
    public function testADoneTaskOutsideAnActiveSprintCannotBeReopened(array $sprints, string $to): void
    {
        $alice = $this->developer('alice');
        $bob = $this->developer('bob');
        $task = $this->persistTask($alice, 'done', sprints: $sprints);
        self::expectException(ReopeningOutsideActiveSprintException::class);

        try {
            $this->service()->transition($task, TaskStatus::from($to), $bob);
        } finally {
            self::assertSame('done', $this->storedStatus($task));
            self::assertSame([], $this->storedAssigneeIds($task));
        }
    }

    public function testADoneTaskInBothAClosedAndAnActiveSprintCanBeReopened(): void
    {
        $alice = $this->developer('alice');
        $task = $this->persistTask($alice, 'done', sprints: ['closed', 'active'], assignees: [$alice]);

        $this->service()->transition($task, TaskStatus::InProgress, $alice);

        self::assertSame('in_progress', $this->storedStatus($task));
    }

    // ---------------------------------------------------------------- outside an active sprint (TASK 119)

    /**
     * @return iterable<string, array{list<string>, string, string}>
     */
    public static function transitionsOutsideAnActiveSprint(): iterable
    {
        foreach (['in the backlog' => [], 'after a closed sprint' => ['closed']] as $where => $sprints) {
            yield 'todo to in_progress '.$where => [$sprints, 'todo', 'in_progress'];
            yield 'in_progress to todo '.$where => [$sprints, 'in_progress', 'todo'];
            yield 'in_progress to done '.$where => [$sprints, 'in_progress', 'done'];
        }
    }

    /**
     * @param list<string> $sprints
     */
    #[DataProvider('transitionsOutsideAnActiveSprint')]
    public function testNoStatusChangeOutsideAnActiveSprint(array $sprints, string $from, string $to): void
    {
        $alice = $this->developer('alice');
        $bob = $this->developer('bob');
        $task = $this->persistTask($alice, $from, sprints: $sprints);

        try {
            $this->service()->transition($task, TaskStatus::from($to), $bob);
            self::fail('StatusTransitionOutsideActiveSprintException expected.');
        } catch (StatusTransitionOutsideActiveSprintException $e) {
            self::assertSame('status_transition_outside_active_sprint', StatusTransitionOutsideActiveSprintException::CODE);
            self::assertNotSame('', trim($e->getMessage()));
        }

        self::assertSame($from, $this->storedStatus($task));
        self::assertSame([], $this->storedAssigneeIds($task), 'No auto-assignment on a refused start.');
        self::assertFalse($this->connection->isTransactionActive());
    }

    public function testTheBlockingIsCheckedBeforeTheActiveSprint(): void
    {
        $alice = $this->developer('alice');
        $task = $this->persistTask($alice, 'todo', blocked: true);
        self::expectException(BlockedTaskStatusChangeException::class);

        $this->service()->transition($task, TaskStatus::InProgress, $alice);
    }

    public function testAForbiddenPairIsCheckedBeforeTheActiveSprint(): void
    {
        $alice = $this->developer('alice');
        $task = $this->persistTask($alice, 'todo');
        self::expectException(InvalidStatusTransitionException::class);

        $this->service()->transition($task, TaskStatus::Done, $alice);
    }

    // ---------------------------------------------------------------- blocked tasks

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function transitionsOfABlockedTask(): iterable
    {
        yield 'todo to in_progress' => ['todo', 'in_progress'];
        yield 'in_progress to todo' => ['in_progress', 'todo'];
        yield 'in_progress to done' => ['in_progress', 'done'];
        yield 'done to in_progress' => ['done', 'in_progress'];
        yield 'done to todo' => ['done', 'todo'];
    }

    #[DataProvider('transitionsOfABlockedTask')]
    public function testABlockedTaskRefusesEveryStatusChange(string $from, string $to): void
    {
        $alice = $this->developer('alice');
        $bob = $this->developer('bob');
        $task = $this->persistTask($alice, $from, sprints: ['active'], blocked: true);
        self::expectException(BlockedTaskStatusChangeException::class);

        try {
            $this->service()->transition($task, TaskStatus::from($to), $bob);
        } finally {
            self::assertSame($from, $this->storedStatus($task));
            self::assertTrue($this->isStoredBlocked($task), 'The task stays blocked.');
            self::assertSame([], $this->storedAssigneeIds($task));
        }
    }

    // ---------------------------------------------------------------- auto-assignment

    public function testToDoToInProgressAssignsTheActorWhenNobodyIsAssigned(): void
    {
        $alice = $this->developer('alice');
        $bob = $this->developer('bob');
        $task = $this->persistTask($alice, 'todo', sprints: ['active']);

        $this->service()->transition($task, TaskStatus::InProgress, $bob);

        self::assertSame('in_progress', $this->storedStatus($task));
        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
    }

    public function testToDoToInProgressKeepsTheExistingAssignees(): void
    {
        $alice = $this->developer('alice');
        $bob = $this->developer('bob');
        $carol = $this->developer('carol');
        $task = $this->persistTask($alice, 'todo', sprints: ['active'], assignees: [$carol]);

        $this->service()->transition($task, TaskStatus::InProgress, $bob);

        self::assertSame([$carol->getId()], $this->storedAssigneeIds($task));
    }

    public function testToDoToInProgressByAnAlreadyAssignedActorChangesNoAssignment(): void
    {
        $alice = $this->developer('alice');
        $bob = $this->developer('bob');
        $carol = $this->developer('carol');
        $task = $this->persistTask($alice, 'todo', sprints: ['active'], assignees: [$carol, $bob]);

        $this->service()->transition($task, TaskStatus::InProgress, $bob);

        self::assertSame('in_progress', $this->storedStatus($task));
        self::assertSame([$carol->getId(), $bob->getId()], $this->storedAssigneeIds($task));
    }

    /**
     * Only To do -> In progress assigns: the other allowed transitions leave the assignees alone.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function transitionsThatNeverAssign(): iterable
    {
        yield 'in_progress to todo' => ['in_progress', 'todo'];
        yield 'in_progress to done' => ['in_progress', 'done'];
        yield 'done to in_progress' => ['done', 'in_progress'];
        yield 'done to todo' => ['done', 'todo'];
    }

    #[DataProvider('transitionsThatNeverAssign')]
    public function testOnlyToDoToInProgressAssigns(string $from, string $to): void
    {
        $alice = $this->developer('alice');
        $bob = $this->developer('bob');
        $task = $this->persistTask($alice, $from, sprints: ['active']);

        $this->service()->transition($task, TaskStatus::from($to), $bob);

        self::assertSame($to, $this->storedStatus($task));
        self::assertSame([], $this->storedAssigneeIds($task));
    }

    // ---------------------------------------------------------------- helpers

    private function service(): TaskStatusTransition
    {
        return self::getContainer()->get(TaskStatusTransition::class);
    }

    private function storedStatus(Task $task): string
    {
        return (string) $this->connection->fetchOne('SELECT status FROM task WHERE id = ?', [$task->getId()]);
    }

    private function isStoredBlocked(Task $task): bool
    {
        $value = $this->connection->fetchOne('SELECT blocked FROM task WHERE id = ?', [$task->getId()]);

        return \in_array($value, [true, 1, '1', 't', 'true'], true);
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
     * A managed developer registered with "<name>@example.com" and the capitalized name.
     */
    private function developer(string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);
        $developer = $registration->register($name.'@example.com', ucfirst($name), self::PASSWORD);

        return $this->managed($developer);
    }

    private function managed(Developer $developer): Developer
    {
        if ($this->entityManager->contains($developer)) {
            return $developer;
        }
        $managed = $this->entityManager->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    /**
     * A task of $creator in a new team, type (associated) and project. The status is written
     * directly in the table (the transition service is not used to build fixtures). $sprints are
     * created in order ('active' or 'closed'; the task is planned in each of them). $assignees are
     * assigned in that order. $blocked blocks the task after the sprints are set up.
     *
     * @param list<string>    $sprints
     * @param list<Developer> $assignees
     */
    private function persistTask(Developer $creator, string $status, array $sprints = [], bool $blocked = false, array $assignees = []): Task
    {
        $team = new Team('Core '.$this->suffix);
        $type = new TaskType('Feature '.$this->suffix);
        $project = new Project('Statuses '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $task = new Task('Move me', $project, $team, $type, $this->managed($creator));
        foreach ([$team, $type, $project, $association, $task] as $entity) {
            $this->entityManager->persist($entity);
        }
        foreach ($assignees as $assignee) {
            $task->assign($this->managed($assignee));
        }
        $this->entityManager->flush();

        foreach ($sprints as $index => $state) {
            $sprint = new Sprint($team, $index + 1, 'Sprint '.($index + 1));
            $this->entityManager->persist($sprint);
            $this->entityManager->persist(SprintOccurrence::planned($sprint, $task, null));
            $this->entityManager->flush();
            if ('closed' === $state) {
                $sprint->close();
                $this->entityManager->flush();
            }
        }

        if ($blocked) {
            $task->block($this->managed($creator), 'Waiting for the API');
            $this->entityManager->flush();
        }

        $this->connection->update('task', ['status' => $status], ['id' => $task->getId()]);
        $this->entityManager->refresh($task);

        return $task;
    }
}
