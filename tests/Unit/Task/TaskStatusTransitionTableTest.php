<?php

namespace App\Tests\Unit\Task;

use App\Domain\Task\TaskStatus;
use App\Service\Task\TaskStatusTransition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TASK 073: the status transition table centralized in TaskStatusTransition::targetsFrom()
 * (used by the transition use case and the task actions). Allowed: To do -> In progress,
 * In progress -> To do / Done, Done -> In progress / To do (the latter only in an active sprint,
 * checked by the use case, not by the table). A status never moves to itself; To do never goes
 * straight to Done.
 *
 * TASK 119 (product rule to validate): status transitions are only allowed for a task taking part
 * in an active sprint; outside of it (backlog, closed sprints only), targetsFrom($from,
 * inActiveSprint: false) is empty.
 */
final class TaskStatusTransitionTableTest extends TestCase
{
    public function testTargetsOfEachStatus(): void
    {
        self::assertSame([TaskStatus::InProgress], TaskStatusTransition::targetsFrom(TaskStatus::ToDo));
        self::assertEqualsCanonicalizing(
            [TaskStatus::ToDo, TaskStatus::Done],
            TaskStatusTransition::targetsFrom(TaskStatus::InProgress),
        );
        self::assertEqualsCanonicalizing(
            [TaskStatus::InProgress, TaskStatus::ToDo],
            TaskStatusTransition::targetsFrom(TaskStatus::Done),
        );
    }

    #[DataProvider('statuses')]
    public function testAStatusNeverMovesToItself(TaskStatus $status): void
    {
        self::assertNotContains($status, TaskStatusTransition::targetsFrom($status));
    }

    public function testToDoNeverGoesStraightToDone(): void
    {
        self::assertNotContains(TaskStatus::Done, TaskStatusTransition::targetsFrom(TaskStatus::ToDo));
    }

    /**
     * TASK 119: outside an active sprint (backlog, or only closed sprints), no status change is
     * allowed at all: the table offers no target, whatever the current status.
     * TaskStatusTransition::targetsFrom(TaskStatus $from, bool $inActiveSprint = true).
     */
    #[DataProvider('statuses')]
    public function testNoTargetOutsideAnActiveSprint(TaskStatus $status): void
    {
        self::assertSame([], TaskStatusTransition::targetsFrom($status, inActiveSprint: false));
    }

    /**
     * TASK 119: in an active sprint, the table is unchanged (and is the default).
     */
    #[DataProvider('statuses')]
    public function testTheTargetsInAnActiveSprintAreTheDefaultOnes(TaskStatus $status): void
    {
        self::assertSame(
            TaskStatusTransition::targetsFrom($status),
            TaskStatusTransition::targetsFrom($status, inActiveSprint: true),
        );
        self::assertNotSame([], TaskStatusTransition::targetsFrom($status, inActiveSprint: true));
    }

    public function testABacklogTaskCanNeitherStartNorFinish(): void
    {
        self::assertNotContains(TaskStatus::InProgress, TaskStatusTransition::targetsFrom(TaskStatus::ToDo, inActiveSprint: false));
        self::assertNotContains(TaskStatus::Done, TaskStatusTransition::targetsFrom(TaskStatus::InProgress, inActiveSprint: false));
    }

    /**
     * @return iterable<string, array{TaskStatus}>
     */
    public static function statuses(): iterable
    {
        foreach (TaskStatus::cases() as $status) {
            yield $status->value => [$status];
        }
    }
}
