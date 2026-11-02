<?php

namespace App\Tests\Unit\TaskType;

use App\Entity\TaskType;
use PHPUnit\Framework\TestCase;

final class TaskTypeTest extends TestCase
{
    public function testConstructorSetsName(): void
    {
        $type = new TaskType('Bugfix');

        self::assertNull($type->getId());
        self::assertSame('Bugfix', $type->getName());
    }

    public function testRenameChangesTheName(): void
    {
        $type = new TaskType('Bugfix');

        $type->rename('Hotfix');

        self::assertSame('Hotfix', $type->getName());
    }

    public function testTimestampsAreSetInUtcAtCreation(): void
    {
        $before = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $type = new TaskType('Bugfix');
        $after = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        self::assertSame('UTC', $type->getCreatedAt()->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $type->getCreatedAt());
        self::assertLessThanOrEqual($after, $type->getCreatedAt());
        self::assertEquals($type->getCreatedAt(), $type->getUpdatedAt());
    }

    public function testNewTypeIsNotDeleted(): void
    {
        $type = new TaskType('Bugfix');

        self::assertFalse($type->isDeleted());
        self::assertNull($type->getDeletedAt());
    }

    public function testMarkAsDeletedIsASoftDeleteDatedInUtc(): void
    {
        $type = new TaskType('Bugfix');

        $before = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $type->markAsDeleted();
        $after = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        self::assertTrue($type->isDeleted());
        $deletedAt = $type->getDeletedAt();
        self::assertNotNull($deletedAt);
        self::assertSame('UTC', $deletedAt->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $deletedAt);
        self::assertLessThanOrEqual($after, $deletedAt);
        // A soft-deleted type keeps its name (sprint histories keep the original type).
        self::assertSame('Bugfix', $type->getName());
    }
}
