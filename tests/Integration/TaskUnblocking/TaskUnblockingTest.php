<?php

namespace App\Tests\Integration\TaskUnblocking;

use App\Domain\Task\Exception\TaskNotBlockedException;
use App\Domain\Task\Exception\UnblockAssignmentRequiredException;
use App\Domain\Task\TaskStatus;
use App\Domain\Task\UnblockAssignment;
use App\Entity\Blockage;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Task\ReadyForWork;
use App\Service\Task\TaskUnblocking;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 042: unblocking a task through the use case.
 *
 * Contract (the implementer must satisfy it):
 * - App\Domain\Task\UnblockAssignment (backed enum, string): AssignSelf = 'self',
 *   ReplaceFirst = 'replace_first'.
 * - App\Domain\Task\Exception\UnblockAssignmentRequiredException extends \DomainException,
 *   with getOptions(): list<string>. Thrown when the actor is not assigned and no choice is
 *   given (options: ['self', 'replace_first'] when the task has assignees, ['self'] otherwise),
 *   and when the choice is ReplaceFirst but the task has no assignee (options: ['self']).
 *   Nothing is changed when it is thrown.
 * - App\Service\Task\TaskUnblocking (autowired service), method
 *     unblock(Task $task, Developer $actor, ?UnblockAssignment $assignment = null): Blockage
 *   - Throws App\Domain\Task\Exception\TaskNotBlockedException (existing) when the task is not
 *     blocked; nothing is changed.
 *   - Actor already assigned: closes the blockage (the choice is not needed; not tested here).
 *   - Choice AssignSelf: the actor is assigned (appended at the end, via TaskAssignments::assignSelf),
 *     then the blockage is closed.
 *   - Choice ReplaceFirst: the FIRST assignee is removed (via TaskAssignments::unassign, any
 *     assignee, deactivated included), the other assignees keep their order, the actor takes the
 *     place of the replaced assignee (TASK 194), then the blockage is closed.
 *   - Closing: the blockage keeps blockedBy/blockedAt/comment, and gets unblockedBy = actor and
 *     unblockedAt. The status is left unchanged (blocking never changed it).
 *   - Every operation flushes. Developers given detached are resolved to managed instances.
 * - Ready for work (App\Service\Task\ReadyForWork::isReady) is computed, never stored: false while
 *   blocked, then evaluated again after the unblocking.
 */
final class TaskUnblockingTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private Project $project;
    private Team $team;
    private TaskType $type;
    private TeamTaskType $association;
    private Developer $creator;
    private Developer $alice;
    private Developer $bob;
    private Developer $carol;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);

        $this->project = new Project('Kanbai');
        $this->team = new Team('Core');
        $this->type = new TaskType('Task 042 test type');
        $this->association = new TeamTaskType($this->team, $this->type);
        $this->entityManager->persist($this->project);
        $this->entityManager->persist($this->team);
        $this->entityManager->persist($this->type);
        $this->entityManager->persist($this->association);
        $this->entityManager->flush();

        $this->creator = $this->newDeveloper('creator@example.com', 'Creator');
        $this->alice = $this->newDeveloper('alice@example.com', 'Alice');
        $this->bob = $this->newDeveloper('bob@example.com', 'Bob');
        $this->carol = $this->newDeveloper('carol@example.com', 'Carol');
    }

    private function newDeveloper(string $email, string $name): Developer
    {
        $developer = new Developer($email, $name);
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    /**
     * A blocked task created by the creator, with the given assignees (in that order), approvers,
     * status and required approvals. The blocking is recorded by Task::block().
     *
     * @param list<Developer> $assignees
     * @param list<Developer> $approvers
     */
    private function blockedTask(
        array $assignees = [],
        TaskStatus $status = TaskStatus::ToDo,
        int $requiredApprovals = 0,
        array $approvers = [],
        ?Developer $blocker = null,
    ): Task {
        $this->association->changeRequiredApprovals($requiredApprovals);
        $task = new Task('Wait for the vendor', $this->project, $this->team, $this->type, $this->creator);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        foreach ($assignees as $assignee) {
            $task->assign($this->developer($assignee));
        }
        foreach ($approvers as $approver) {
            $task->approve($this->developer($approver));
        }
        $this->forceStatus($task, $status);
        $task->block($this->developer($blocker ?? $this->creator), 'Waiting for the vendor');
        $this->entityManager->flush();

        return $task;
    }

    /**
     * The status has no setter yet (status transitions are not implemented): set through reflection.
     */
    private function forceStatus(Task $task, TaskStatus $status): void
    {
        (new \ReflectionProperty(Task::class, 'status'))->setValue($task, $status);
    }

    private function developer(Developer $developer): Developer
    {
        $managed = $this->entityManager->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function reload(int $id): Task
    {
        $this->entityManager->clear();
        $task = $this->entityManager->find(Task::class, $id);
        self::assertNotNull($task);

        return $task;
    }

    private function unblocking(): TaskUnblocking
    {
        return self::getContainer()->get(TaskUnblocking::class);
    }

    private function readyForWork(Task $task): bool
    {
        return self::getContainer()->get(ReadyForWork::class)->isReady($task);
    }

    /**
     * @return list<int>
     */
    private function assigneeIds(Task $task): array
    {
        return array_map(static fn (Developer $developer): int => (int) $developer->getId(), $task->getAssignees());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function blockageRows(int $taskId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT blocked_by_id, blocked_at, comment, unblocked_by_id, unblocked_at FROM blockage WHERE task_id = ? ORDER BY blocked_at',
            [$taskId],
        );
    }

    // ---------------------------------------------------------------- assignee unblocks

    public function testTheAssigneeUnblocksAndTheStatusIsRestored(): void
    {
        $task = $this->blockedTask(assignees: [$this->alice], status: TaskStatus::InProgress);
        $id = $task->getId();
        self::assertIsInt($id);

        $closed = $this->unblocking()->unblock($this->reload($id), $this->developer($this->alice));

        self::assertInstanceOf(Blockage::class, $closed);
        $reloaded = $this->reload($id);
        self::assertFalse($reloaded->isBlocked());
        self::assertNull($reloaded->getCurrentBlockage());
        self::assertSame(TaskStatus::InProgress, $reloaded->getStatus());
        self::assertSame([$this->alice->getId()], $this->assigneeIds($reloaded));
    }

    public function testTheClosedBlockageKeepsTheBlockingAuthorAndTimestampAndAddsTheUnblocking(): void
    {
        $task = $this->blockedTask(assignees: [$this->alice], blocker: $this->bob);
        $id = $task->getId();
        $before = $this->blockageRows($id);
        self::assertCount(1, $before);
        self::assertNull($before[0]['unblocked_by_id']);
        self::assertNull($before[0]['unblocked_at']);

        $this->unblocking()->unblock($this->reload($id), $this->developer($this->alice));

        $rows = $this->blockageRows($id);
        self::assertCount(1, $rows);
        self::assertSame($before[0]['blocked_by_id'], $rows[0]['blocked_by_id']);
        self::assertSame((int) $this->bob->getId(), (int) $rows[0]['blocked_by_id']);
        self::assertSame($before[0]['blocked_at'], $rows[0]['blocked_at']);
        self::assertSame('Waiting for the vendor', $rows[0]['comment']);
        self::assertSame((int) $this->alice->getId(), (int) $rows[0]['unblocked_by_id']);
        self::assertNotNull($rows[0]['unblocked_at']);
        self::assertGreaterThan($rows[0]['blocked_at'], $rows[0]['unblocked_at']);
    }

    public function testTheAssigneeUnblocksWithoutAnyChoiceAndTheListOfAssigneesIsUntouched(): void
    {
        $task = $this->blockedTask(assignees: [$this->carol, $this->alice]);
        $id = $task->getId();

        $this->unblocking()->unblock($this->reload($id), $this->developer($this->alice));

        self::assertSame([$this->carol->getId(), $this->alice->getId()], $this->assigneeIds($this->reload($id)));
    }

    // ---------------------------------------------------------------- non-assignee without a choice

    public function testANonAssigneeWithoutChoiceIsAskedToChooseAndNothingChanges(): void
    {
        $task = $this->blockedTask(assignees: [$this->carol]);
        $id = $task->getId();

        try {
            $this->unblocking()->unblock($this->reload($id), $this->developer($this->bob));
            self::fail('A non-assignee must not unblock without a choice.');
        } catch (UnblockAssignmentRequiredException $e) {
            self::assertSame([UnblockAssignment::AssignSelf->value, UnblockAssignment::ReplaceFirst->value], $e->getOptions());
        }

        $reloaded = $this->reload($id);
        self::assertTrue($reloaded->isBlocked());
        self::assertSame([$this->carol->getId()], $this->assigneeIds($reloaded));
        self::assertCount(1, $this->blockageRows($id));
        self::assertNull($this->blockageRows($id)[0]['unblocked_at']);
    }

    public function testANonAssigneeOnATaskWithoutAssigneesOnlyOffersToAssignHimself(): void
    {
        $task = $this->blockedTask();
        $id = $task->getId();

        try {
            $this->unblocking()->unblock($this->reload($id), $this->developer($this->bob));
            self::fail('A non-assignee must not unblock without a choice.');
        } catch (UnblockAssignmentRequiredException $e) {
            self::assertSame([UnblockAssignment::AssignSelf->value], $e->getOptions());
        }

        self::assertTrue($this->reload($id)->isBlocked());
    }

    public function testReplaceFirstOnATaskWithoutAssigneeIsRefusedAndNothingChanges(): void
    {
        $task = $this->blockedTask();
        $id = $task->getId();

        try {
            $this->unblocking()->unblock($this->reload($id), $this->developer($this->bob), UnblockAssignment::ReplaceFirst);
            self::fail('There is no assignee to replace.');
        } catch (UnblockAssignmentRequiredException $e) {
            self::assertSame([UnblockAssignment::AssignSelf->value], $e->getOptions());
        }

        $reloaded = $this->reload($id);
        self::assertTrue($reloaded->isBlocked());
        self::assertSame([], $this->assigneeIds($reloaded));
    }

    // ---------------------------------------------------------------- choice: assign himself

    public function testAssignSelfAssignsTheActorAtTheEndAndUnblocks(): void
    {
        $task = $this->blockedTask(assignees: [$this->carol], status: TaskStatus::InProgress);
        $id = $task->getId();

        $this->unblocking()->unblock($this->reload($id), $this->developer($this->bob), UnblockAssignment::AssignSelf);

        $reloaded = $this->reload($id);
        self::assertFalse($reloaded->isBlocked());
        self::assertSame(TaskStatus::InProgress, $reloaded->getStatus());
        self::assertSame([$this->carol->getId(), $this->bob->getId()], $this->assigneeIds($reloaded));
        $rows = $this->blockageRows($id);
        self::assertSame((int) $this->bob->getId(), (int) $rows[0]['unblocked_by_id']);
        self::assertNotNull($rows[0]['unblocked_at']);
    }

    public function testAssignSelfOnATaskWithoutAssigneesMakesTheActorTheOnlyOne(): void
    {
        $task = $this->blockedTask();
        $id = $task->getId();

        $this->unblocking()->unblock($this->reload($id), $this->developer($this->bob), UnblockAssignment::AssignSelf);

        self::assertSame([$this->bob->getId()], $this->assigneeIds($this->reload($id)));
        self::assertFalse($this->reload($id)->isBlocked());
    }

    // ---------------------------------------------------------------- choice: replace the first assignee

    public function testReplaceFirstPutsTheActorInPlaceOfTheFirstAssigneeAndKeepsTheOthers(): void
    {
        $task = $this->blockedTask(assignees: [$this->carol, $this->alice, $this->bob]);
        $id = $task->getId();
        $dave = $this->newDeveloper('dave@example.com', 'Dave');

        $this->unblocking()->unblock($this->reload($id), $this->developer($dave), UnblockAssignment::ReplaceFirst);

        $reloaded = $this->reload($id);
        self::assertFalse($reloaded->isBlocked());
        self::assertSame([$dave->getId(), $this->alice->getId(), $this->bob->getId()], $this->assigneeIds($reloaded));
        $rows = $this->blockageRows($id);
        self::assertSame((int) $dave->getId(), (int) $rows[0]['unblocked_by_id']);
    }

    public function testReplaceFirstWithASingleAssigneeLeavesTheActorAsTheOnlyOne(): void
    {
        $task = $this->blockedTask(assignees: [$this->carol]);
        $id = $task->getId();

        $this->unblocking()->unblock($this->reload($id), $this->developer($this->bob), UnblockAssignment::ReplaceFirst);

        self::assertSame([$this->bob->getId()], $this->assigneeIds($this->reload($id)));
        self::assertFalse($this->reload($id)->isBlocked());
    }

    public function testAnAssigneeWhoIsDeactivatedCanBeReplacedByAnotherDeveloper(): void
    {
        $task = $this->blockedTask(assignees: [$this->carol]);
        $id = $task->getId();
        $this->developer($this->carol)->deactivate();
        $this->entityManager->flush();

        $this->unblocking()->unblock($this->reload($id), $this->developer($this->bob), UnblockAssignment::ReplaceFirst);

        $reloaded = $this->reload($id);
        self::assertFalse($reloaded->isBlocked());
        self::assertSame([$this->bob->getId()], $this->assigneeIds($reloaded));
    }

    public function testADeactivatedFirstAssigneeIsReplacedAndTheOthersAreKept(): void
    {
        $task = $this->blockedTask(assignees: [$this->carol, $this->alice]);
        $id = $task->getId();
        $this->developer($this->carol)->deactivate();
        $this->entityManager->flush();

        $this->unblocking()->unblock($this->reload($id), $this->developer($this->bob), UnblockAssignment::ReplaceFirst);

        self::assertSame([$this->bob->getId(), $this->alice->getId()], $this->assigneeIds($this->reload($id)));
    }

    // ---------------------------------------------------------------- not blocked

    public function testUnblockingATaskThatIsNotBlockedFails(): void
    {
        $task = $this->blockedTask(assignees: [$this->alice]);
        $id = $task->getId();
        $this->unblocking()->unblock($this->reload($id), $this->developer($this->alice));

        $this->expectException(TaskNotBlockedException::class);
        $this->unblocking()->unblock($this->reload($id), $this->developer($this->alice));
    }

    public function testUnblockingATaskThatIsNotBlockedChangesNothing(): void
    {
        $task = $this->reload($this->persistPlainTask());
        $id = $task->getId();
        self::assertFalse($task->isBlocked());

        try {
            $this->unblocking()->unblock($task, $this->developer($this->alice), UnblockAssignment::AssignSelf);
            self::fail('The task is not blocked.');
        } catch (TaskNotBlockedException) {
        }

        self::assertSame([], $this->assigneeIds($this->reload($id)));
        self::assertSame([], $this->blockageRows($id));
    }

    private function persistPlainTask(): int
    {
        $task = new Task('Never blocked', $this->project, $this->team, $this->type, $this->creator);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return (int) $task->getId();
    }

    // ---------------------------------------------------------------- ready for work and history

    public function testReadyForWorkIsRecomputedAfterTheUnblocking(): void
    {
        $task = $this->blockedTask(assignees: [$this->alice], requiredApprovals: 1, approvers: [$this->bob]);
        $id = $task->getId();
        self::assertFalse($this->readyForWork($this->reload($id)), 'A blocked task is never ready for work.');

        $this->unblocking()->unblock($this->reload($id), $this->developer($this->alice));

        self::assertTrue($this->readyForWork($this->reload($id)));
    }

    public function testATaskWithoutRequiredApprovalsIsReadyAgainOnceUnblocked(): void
    {
        $task = $this->blockedTask(assignees: [$this->alice]);
        $id = $task->getId();
        self::assertFalse($this->readyForWork($this->reload($id)));

        $this->unblocking()->unblock($this->reload($id), $this->developer($this->alice));

        self::assertTrue($this->readyForWork($this->reload($id)));
    }

    public function testEachBlockingCycleIsKeptAndClosedByItsOwnUnblocking(): void
    {
        $task = $this->blockedTask(assignees: [$this->alice]);
        $id = $task->getId();
        $this->unblocking()->unblock($this->reload($id), $this->developer($this->alice));

        $reloaded = $this->reload($id);
        $reloaded->block($this->developer($this->bob), 'Second wait');
        $this->entityManager->flush();
        $this->unblocking()->unblock($this->reload($id), $this->developer($this->carol), UnblockAssignment::ReplaceFirst);

        $rows = $this->blockageRows($id);
        self::assertCount(2, $rows);
        self::assertSame((int) $this->alice->getId(), (int) $rows[0]['unblocked_by_id']);
        self::assertSame((int) $this->bob->getId(), (int) $rows[1]['blocked_by_id']);
        self::assertSame((int) $this->carol->getId(), (int) $rows[1]['unblocked_by_id']);
        self::assertNotNull($rows[1]['unblocked_at']);
        self::assertSame([$this->carol->getId()], $this->assigneeIds($this->reload($id)));
    }
}
