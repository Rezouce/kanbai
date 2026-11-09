<?php

namespace App\Tests\Unit\Task;

use App\Domain\Task\ClosedTaskLockRule;
use App\Domain\Task\Exception\TaskLockedAfterClosingException;
use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TASK 117: a Done task that has taken part in a closed sprint is frozen.
 *
 * Contract:
 * - App\Domain\Task\ClosedTaskLockRule (final, not instantiable, like TaskDeletionRule), pure:
 *   ClosedTaskLockRule::isLocked(Task $task, bool $inActiveSprint, bool $hasTakenPartInAClosedSprint): bool
 *   ClosedTaskLockRule::assertNotLocked(Task $task, bool $inActiveSprint, bool $hasTakenPartInAClosedSprint): void
 *     throws App\Domain\Task\Exception\TaskLockedAfterClosingException (a \DomainException,
 *     message naming the task) when locked.
 * - Locked iff the task is Done AND has taken part in at least one closed sprint AND is not in an
 *   active sprint. While the task is in an active sprint (Done in sprint 2 after an unfinished
 *   sprint 1), its Done is not definitive yet (it can be reopened in that sprint): the active
 *   sprint rules apply instead, unchanged.
 * - Frozen: title, description, DoD, story points, project, team, type, direct attachments and
 *   approvals. Assignments and comments stay allowed (TASK 030), they do not call this rule.
 * - The services call it with SprintOccurrenceRepository::isInActiveSprint() and a new
 *   "has taken part in a closed sprint" query (an occurrence whose sprint has an endedAt).
 */
final class ClosedTaskLockRuleTest extends TestCase
{
    private Task $task;

    protected function setUp(): void
    {
        $creator = new Developer('creator@example.com', 'Creator');
        $this->task = new Task('Fix the login page', new Project('Kanbai'), new Team('Core'), new TaskType('Feature'), $creator);
    }

    /**
     * @return iterable<string, array{TaskStatus, bool, bool, bool}>
     */
    public static function cases(): iterable
    {
        yield 'done, closed sprint, back out of any sprint' => [TaskStatus::Done, false, true, true];
        yield 'done, never in a closed sprint' => [TaskStatus::Done, false, false, false];
        yield 'done in an active sprint only' => [TaskStatus::Done, true, false, false];
        yield 'done in an active sprint after a closed one' => [TaskStatus::Done, true, true, false];
        yield 'to do after a closed sprint' => [TaskStatus::ToDo, false, true, false];
        yield 'in progress after a closed sprint' => [TaskStatus::InProgress, false, true, false];
        yield 'to do, never in a sprint' => [TaskStatus::ToDo, false, false, false];
    }

    #[DataProvider('cases')]
    public function testIsLocked(TaskStatus $status, bool $inActiveSprint, bool $closedSprint, bool $locked): void
    {
        $this->task->moveToStatus($status);

        self::assertSame($locked, ClosedTaskLockRule::isLocked($this->task, $inActiveSprint, $closedSprint));
    }

    public function testAssertNotLockedThrowsForAFrozenTask(): void
    {
        $this->task->moveToStatus(TaskStatus::Done);

        try {
            ClosedTaskLockRule::assertNotLocked($this->task, false, true);
            self::fail('A Done task of a closed sprint must be locked.');
        } catch (TaskLockedAfterClosingException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
            self::assertStringContainsString('Fix the login page', $exception->getMessage());
        }
        self::assertSame(TaskStatus::Done, $this->task->getStatus(), 'The rule is pure: it changes nothing.');
    }

    public function testAssertNotLockedAcceptsAnEditableTask(): void
    {
        $this->task->moveToStatus(TaskStatus::ToDo);
        ClosedTaskLockRule::assertNotLocked($this->task, false, true);

        $this->task->moveToStatus(TaskStatus::Done);
        ClosedTaskLockRule::assertNotLocked($this->task, true, true);

        self::assertFalse(ClosedTaskLockRule::isLocked($this->task, true, true));
    }
}
