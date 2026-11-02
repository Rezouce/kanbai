<?php

namespace App\Tests\Unit\Task;

use App\Domain\Task\TaskStatus;
use PHPUnit\Framework\TestCase;

final class TaskStatusTest extends TestCase
{
    public function testStatusIsAStringBackedEnum(): void
    {
        self::assertTrue(enum_exists(TaskStatus::class));
        self::assertTrue(is_subclass_of(TaskStatus::class, \BackedEnum::class));
        self::assertSame('string', (string) new \ReflectionEnum(TaskStatus::class)->getBackingType());
    }

    public function testCasesAndValuesInWorkflowOrder(): void
    {
        self::assertSame(
            ['ToDo' => 'todo', 'InProgress' => 'in_progress', 'Done' => 'done'],
            array_combine(
                array_map(static fn (TaskStatus $status): string => $status->name, TaskStatus::cases()),
                array_map(static fn (TaskStatus $status): string => $status->value, TaskStatus::cases()),
            ),
        );
    }

    public function testStatusCanBeBuiltFromItsStoredValue(): void
    {
        self::assertSame(TaskStatus::ToDo, TaskStatus::from('todo'));
        self::assertSame(TaskStatus::InProgress, TaskStatus::from('in_progress'));
        self::assertSame(TaskStatus::Done, TaskStatus::from('done'));
        self::assertNull(TaskStatus::tryFrom('blocked'));
    }
}
