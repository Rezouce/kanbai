<?php

namespace App\Tests\Unit\Sprint;

use App\Domain\Sprint\ExpectedStatus;
use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract (TASK 011):
 * - SprintOccurrence::planned(Sprint $sprint, Task $task, ?float $plannedStoryPoints): a task selected at
 *   sprint start. Snapshots the task status (statusAtStart), its story points (initialTotalStoryPoints) and
 *   its type (typeAtEntry). expectedStatus is computed at that moment (rule of TASK 058): InProgress when
 *   both values are known and planned < initial total, or when neither is known (TASK 141: task
 *   without story points); Done otherwise.
 * - SprintOccurrence::addedDuringSprint(Sprint $sprint, Task $task): "Not planned" — addedAfterStart true,
 *   statusAtStart = the current status of the task (TASK 122: the status it actually enters the sprint
 *   with; SprintTaskAddition moves a task that never took part in a sprint to To do first),
 *   plannedStoryPoints null, expectedStatus NotPlanned; total story points and type are still snapshotted.
 * - addedAt is set at creation, in UTC.
 * - recordClosing(TaskStatus $statusAtEnd, float $doneStoryPoints, ?float $revisedRemainingStoryPoints)
 *   stores the closing data (validation and comments: TASK 052/053) and never
 *   alters the start snapshot.
 * - Snapshots are copies: later changes of the task do not affect them.
 */
final class SprintOccurrenceTest extends TestCase
{
    private Sprint $sprint;
    private Task $task;
    private TaskType $type;

    protected function setUp(): void
    {
        $team = new Team('Backend');
        $this->type = new TaskType('Feature development');
        $this->task = new Task('Implement the login page', new Project('Kanbai'), $team, $this->type, new Developer('creator@example.com', 'Creator'));
        $this->sprint = new Sprint($team, 1, 'Sprint 1 - Backend', new \DateTimeImmutable('2026-03-02 09:00:00', new \DateTimeZone('UTC')));
    }

    private static function setTaskStatus(Task $task, TaskStatus $status): void
    {
        // No status setter yet (transitions belong to later tasks).
        new \ReflectionProperty(Task::class, 'status')->setValue($task, $status);
    }

    public function testExpectedStatusCases(): void
    {
        self::assertSame(['InProgress', 'Done', 'NotPlanned'], array_map(static fn (ExpectedStatus $status): string => $status->name, ExpectedStatus::cases()));
        self::assertSame('in_progress', ExpectedStatus::InProgress->value);
        self::assertSame('done', ExpectedStatus::Done->value);
        self::assertSame('not_planned', ExpectedStatus::NotPlanned->value);
    }

    public function testPlannedOccurrenceSnapshotsTheTaskAtSprintStart(): void
    {
        self::setTaskStatus($this->task, TaskStatus::InProgress);
        $this->task->setStoryPoints(5.0);

        $before = new \DateTimeImmutable();
        $occurrence = SprintOccurrence::planned($this->sprint, $this->task, 3.5);
        $after = new \DateTimeImmutable();

        self::assertNull($occurrence->getId());
        self::assertSame($this->sprint, $occurrence->getSprint());
        self::assertSame($this->task, $occurrence->getTask());
        self::assertFalse($occurrence->isAddedAfterStart());
        self::assertSame(TaskStatus::InProgress, $occurrence->getStatusAtStart());
        self::assertSame(3.5, $occurrence->getPlannedStoryPoints());
        self::assertSame(5.0, $occurrence->getInitialTotalStoryPoints());
        self::assertSame($this->type, $occurrence->getTypeAtEntry());
        self::assertSame('UTC', $occurrence->getAddedAt()->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $occurrence->getAddedAt());
        self::assertLessThanOrEqual($after, $occurrence->getAddedAt());

        // Closing data is unknown until the sprint is closed.
        self::assertNull($occurrence->getStatusAtEnd());
        self::assertNull($occurrence->getDoneStoryPoints());
        self::assertNull($occurrence->getRevisedRemainingStoryPoints());
    }

    /**
     * @return iterable<string, array{?float, ?float, ExpectedStatus}>
     */
    public static function expectedStatuses(): iterable
    {
        yield 'planned below total' => [5.0, 3.0, ExpectedStatus::InProgress];
        yield 'planned below total, decimals' => [1.0, 0.5, ExpectedStatus::InProgress];
        yield 'planned equal to total' => [5.0, 5.0, ExpectedStatus::Done];
        yield 'zero planned on a zero total' => [0.0, 0.0, ExpectedStatus::Done];
        yield 'no story points at all (TASK 141)' => [null, null, ExpectedStatus::InProgress];
        yield 'estimated total, no forecast (TASK 141)' => [5.0, null, ExpectedStatus::Done];
    }

    #[DataProvider('expectedStatuses')]
    public function testExpectedStatusOfAPlannedOccurrenceIsComputedAtSprintStart(?float $total, ?float $planned, ExpectedStatus $expected): void
    {
        $this->task->setStoryPoints($total);

        $occurrence = SprintOccurrence::planned($this->sprint, $this->task, $planned);

        self::assertSame($expected, $occurrence->getExpectedStatus());
        self::assertSame($planned, $occurrence->getPlannedStoryPoints());
        self::assertSame($total, $occurrence->getInitialTotalStoryPoints());
    }

    public function testOccurrenceAddedDuringTheSprintIsNotPlanned(): void
    {
        self::setTaskStatus($this->task, TaskStatus::InProgress);
        $this->task->setStoryPoints(2.0);

        $before = new \DateTimeImmutable();
        $occurrence = SprintOccurrence::addedDuringSprint($this->sprint, $this->task);
        $after = new \DateTimeImmutable();

        self::assertSame($this->sprint, $occurrence->getSprint());
        self::assertSame($this->task, $occurrence->getTask());
        self::assertTrue($occurrence->isAddedAfterStart());
        self::assertSame(TaskStatus::InProgress, $occurrence->getStatusAtStart());
        self::assertSame(ExpectedStatus::NotPlanned, $occurrence->getExpectedStatus());
        self::assertNull($occurrence->getPlannedStoryPoints());
        self::assertSame(2.0, $occurrence->getInitialTotalStoryPoints());
        self::assertSame($this->type, $occurrence->getTypeAtEntry());
        self::assertSame('UTC', $occurrence->getAddedAt()->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $occurrence->getAddedAt());
        self::assertLessThanOrEqual($after, $occurrence->getAddedAt());
        self::assertNull($occurrence->getStatusAtEnd());
        self::assertNull($occurrence->getDoneStoryPoints());
        self::assertNull($occurrence->getRevisedRemainingStoryPoints());
    }

    public function testRecordClosingStoresTheClosingDataAndKeepsTheStartSnapshot(): void
    {
        $this->task->setStoryPoints(8.0);
        $occurrence = SprintOccurrence::planned($this->sprint, $this->task, 5.0);

        $occurrence->recordClosing(TaskStatus::InProgress, 4.0, 6.0);

        self::assertSame(TaskStatus::InProgress, $occurrence->getStatusAtEnd());
        self::assertSame(4.0, $occurrence->getDoneStoryPoints());
        self::assertSame(6.0, $occurrence->getRevisedRemainingStoryPoints());

        self::assertSame(TaskStatus::ToDo, $occurrence->getStatusAtStart());
        self::assertSame(5.0, $occurrence->getPlannedStoryPoints());
        self::assertSame(8.0, $occurrence->getInitialTotalStoryPoints());
        self::assertSame(ExpectedStatus::InProgress, $occurrence->getExpectedStatus());
        self::assertFalse($occurrence->isAddedAfterStart());
    }

    public function testRecordClosingWithoutComment(): void
    {
        $this->task->setStoryPoints(3.0);
        $occurrence = SprintOccurrence::addedDuringSprint($this->sprint, $this->task);

        $occurrence->recordClosing(TaskStatus::Done, 0.0, 0.0);

        self::assertSame(TaskStatus::Done, $occurrence->getStatusAtEnd());
        self::assertSame(0.0, $occurrence->getDoneStoryPoints());
        self::assertSame(0.0, $occurrence->getRevisedRemainingStoryPoints());
        self::assertSame(TaskStatus::ToDo, $occurrence->getStatusAtStart());
        self::assertSame(ExpectedStatus::NotPlanned, $occurrence->getExpectedStatus());
    }

    public function testLaterChangesOfTheTaskDoNotAlterTheSnapshot(): void
    {
        $this->task->setStoryPoints(5.0);
        $occurrence = SprintOccurrence::planned($this->sprint, $this->task, 3.0);

        $this->task->setStoryPoints(13.0);
        $this->task->setTitle('Renamed task');
        self::setTaskStatus($this->task, TaskStatus::Done);
        // No type setter yet (reassignment belongs to TASK 024/025).
        new \ReflectionProperty(Task::class, 'type')->setValue($this->task, new TaskType('Bugfix'));

        self::assertSame(TaskStatus::ToDo, $occurrence->getStatusAtStart());
        self::assertSame(5.0, $occurrence->getInitialTotalStoryPoints());
        self::assertSame(3.0, $occurrence->getPlannedStoryPoints());
        self::assertSame(ExpectedStatus::InProgress, $occurrence->getExpectedStatus());
        self::assertSame($this->type, $occurrence->getTypeAtEntry());
    }

    public function testATaskHasADistinctOccurrencePerSprint(): void
    {
        $this->task->setStoryPoints(8.0);
        $first = SprintOccurrence::planned($this->sprint, $this->task, 5.0);
        $first->recordClosing(TaskStatus::InProgress, 5.0, 3.0);
        $this->sprint->close(new \DateTimeImmutable('2026-03-16 17:00:00', new \DateTimeZone('UTC')));

        self::setTaskStatus($this->task, TaskStatus::InProgress);
        $this->task->setStoryPoints(3.0);
        $nextSprint = new Sprint($this->sprint->getTeam(), 2, 'Sprint 2 - Backend', new \DateTimeImmutable('2026-03-16 18:00:00', new \DateTimeZone('UTC')));
        $second = SprintOccurrence::planned($nextSprint, $this->task, 3.0);

        self::assertNotSame($first, $second);
        self::assertSame($this->sprint, $first->getSprint());
        self::assertSame($nextSprint, $second->getSprint());

        self::assertSame(TaskStatus::ToDo, $first->getStatusAtStart());
        self::assertSame(8.0, $first->getInitialTotalStoryPoints());
        self::assertSame(5.0, $first->getPlannedStoryPoints());
        self::assertSame(ExpectedStatus::InProgress, $first->getExpectedStatus());
        self::assertSame(TaskStatus::InProgress, $first->getStatusAtEnd());

        self::assertSame(TaskStatus::InProgress, $second->getStatusAtStart());
        self::assertSame(3.0, $second->getInitialTotalStoryPoints());
        self::assertSame(3.0, $second->getPlannedStoryPoints());
        self::assertSame(ExpectedStatus::Done, $second->getExpectedStatus());
        self::assertNull($second->getStatusAtEnd());
    }
}
