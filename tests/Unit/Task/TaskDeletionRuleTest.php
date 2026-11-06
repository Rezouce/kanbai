<?php

namespace App\Tests\Unit\Task;

use App\Domain\Task\Exception\DeletionCommentRequiredException;
use App\Domain\Task\Exception\DoneTaskCannotBeDeletedException;
use App\Domain\Task\Exception\TaskAlreadyArchivedException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
use App\Domain\Task\TaskDeletionOutcome;
use App\Domain\Task\TaskDeletionRule;
use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TASK 108 (TASK 073 DoD "suppressions et archivages"): the deletion / archiving rules of
 * App\Service\Task\TaskDeletion, extracted into a pure function so they are unit-testable.
 *
 * Contract:
 * - App\Domain\Task\TaskDeletionRule (final, not instantiable, like SprintStartRule):
 *   TaskDeletionRule::decide(Task $task, bool $inActiveSprint, bool $hasParticipatedInASprint, ?string $comment): TaskDeletionOutcome
 *   Pure: reads the task, changes nothing (neither archives nor deletes). Checked in order:
 *   1. archived task: TaskAlreadyArchivedException;
 *   2. Done task, whatever its sprint history: DoneTaskCannotBeDeletedException;
 *   3. task in an active sprint: TaskLockedInActiveSprintException;
 *   4. task that has taken part in a sprint (all closed): TaskDeletionOutcome::Archived, the
 *      comment being mandatory (null or blank: DeletionCommentRequiredException);
 *   5. otherwise TaskDeletionOutcome::Deleted, the comment is ignored.
 * - TaskDeletion::delete() applies this rule (single source of truth) under its locks, then
 *   archives (Task::archive($actor, $comment)) or physically deletes accordingly.
 */
final class TaskDeletionRuleTest extends TestCase
{
    private Developer $actor;
    private Task $task;

    protected function setUp(): void
    {
        $creator = new Developer('creator@example.com', 'Creator');
        $this->actor = new Developer('alice@example.com', 'Alice');
        $this->task = new Task('Fix the login page', new Project('Kanbai'), new Team('Core'), new TaskType('Feature'), $creator);
    }

    public function testATaskThatNeverTookPartInASprintIsDeleted(): void
    {
        self::assertSame(TaskDeletionOutcome::Deleted, TaskDeletionRule::decide($this->task, false, false, null));
        self::assertFalse($this->task->isArchived(), 'The rule is pure: it changes nothing.');
    }

    public function testTheCommentIsIgnoredForAPhysicalDeletion(): void
    {
        self::assertSame(TaskDeletionOutcome::Deleted, TaskDeletionRule::decide($this->task, false, false, 'Duplicate'));
        self::assertSame(TaskDeletionOutcome::Deleted, TaskDeletionRule::decide($this->task, false, false, '   '));
    }

    public function testAnInProgressTaskOutsideAnySprintIsDeleted(): void
    {
        $this->task->moveToStatus(TaskStatus::InProgress);

        self::assertSame(TaskDeletionOutcome::Deleted, TaskDeletionRule::decide($this->task, false, false, null));
    }

    public function testATaskThatTookPartInAClosedSprintIsArchived(): void
    {
        self::assertSame(TaskDeletionOutcome::Archived, TaskDeletionRule::decide($this->task, false, true, 'No longer needed'));
        self::assertFalse($this->task->isArchived(), 'The rule is pure: archiving is done by TaskDeletion.');
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function missingComments(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'blank' => ["  \t\n "];
    }

    #[DataProvider('missingComments')]
    public function testArchivingRequiresAComment(?string $comment): void
    {
        $this->expectException(DeletionCommentRequiredException::class);

        TaskDeletionRule::decide($this->task, false, true, $comment);
    }

    public function testAnArchivedTaskCannotBeDeletedNorArchivedAgain(): void
    {
        $this->task->archive($this->actor, 'First archiving');

        foreach ([[false, false], [false, true], [true, true]] as [$inActiveSprint, $participated]) {
            try {
                TaskDeletionRule::decide($this->task, $inActiveSprint, $participated, 'Again');
                self::fail('An archived task must be refused.');
            } catch (TaskAlreadyArchivedException) {
            }
        }

        self::assertSame('First archiving', $this->task->getArchiveComment());
    }

    public function testArchivedIsCheckedBeforeDone(): void
    {
        $this->task->moveToStatus(TaskStatus::Done);
        $this->task->archive($this->actor, 'Archived');

        $this->expectException(TaskAlreadyArchivedException::class);

        TaskDeletionRule::decide($this->task, true, true, null);
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function sprintHistories(): iterable
    {
        yield 'never in a sprint' => [false, false];
        yield 'in closed sprints only' => [false, true];
        yield 'in the active sprint' => [true, true];
    }

    #[DataProvider('sprintHistories')]
    public function testADoneTaskCannotBeDeletedWhateverItsSprintHistory(bool $inActiveSprint, bool $participated): void
    {
        $this->task->moveToStatus(TaskStatus::Done);

        $this->expectException(DoneTaskCannotBeDeletedException::class);

        TaskDeletionRule::decide($this->task, $inActiveSprint, $participated, 'Comment');
    }

    public function testATaskInAnActiveSprintIsLocked(): void
    {
        $this->expectException(TaskLockedInActiveSprintException::class);

        TaskDeletionRule::decide($this->task, true, true, 'Comment');
    }

    public function testTheActiveSprintIsCheckedBeforeTheMissingComment(): void
    {
        $this->expectException(TaskLockedInActiveSprintException::class);

        TaskDeletionRule::decide($this->task, true, true, null);
    }

    public function testArchivingTheTaskKeepsTheActorAndTheComment(): void
    {
        // What TaskDeletion does on an Archived outcome.
        $outcome = TaskDeletionRule::decide($this->task, false, true, 'Out of scope');
        self::assertSame(TaskDeletionOutcome::Archived, $outcome);

        $this->task->archive($this->actor, 'Out of scope');

        self::assertTrue($this->task->isArchived());
        self::assertSame($this->actor, $this->task->getArchivedBy());
        self::assertSame('Out of scope', $this->task->getArchiveComment());
        self::assertSame('Fix the login page', $this->task->getTitle(), 'The content is kept.');
    }

    public function testTheRuleIsNotInstantiable(): void
    {
        self::assertFalse((new \ReflectionClass(TaskDeletionRule::class))->isInstantiable());
    }
}
