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
     * @return iterable<string, array{TaskStatus}>
     */
    public static function statuses(): iterable
    {
        foreach (TaskStatus::cases() as $status) {
            yield $status->value => [$status];
        }
    }
}
