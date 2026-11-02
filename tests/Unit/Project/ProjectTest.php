<?php

namespace App\Tests\Unit\Project;

use App\Entity\Project;
use PHPUnit\Framework\TestCase;

final class ProjectTest extends TestCase
{
    public function testConstructorSetsNameAndNoUrlByDefault(): void
    {
        $project = new Project('Kanbai');

        self::assertNull($project->getId());
        self::assertSame('Kanbai', $project->getName());
        self::assertNull($project->getUrl());
    }

    public function testConstructorAcceptsAnOptionalUrl(): void
    {
        $project = new Project('Kanbai', 'https://kanbai.example.com');

        self::assertSame('https://kanbai.example.com', $project->getUrl());
    }

    public function testProjectCanBeRenamed(): void
    {
        $project = new Project('Kanbai');

        $project->rename('Kanbai v2');

        self::assertSame('Kanbai v2', $project->getName());
    }

    public function testUrlCanBeChangedAndRemoved(): void
    {
        $project = new Project('Kanbai');

        $project->setUrl('https://first.example.com');
        self::assertSame('https://first.example.com', $project->getUrl());

        $project->setUrl('https://second.example.com');
        self::assertSame('https://second.example.com', $project->getUrl());

        $project->setUrl(null);
        self::assertNull($project->getUrl());
    }

    public function testUrlIsTrimmed(): void
    {
        $project = new Project('Kanbai', '  https://kanbai.example.com  ');
        self::assertSame('https://kanbai.example.com', $project->getUrl());

        $project->setUrl(' https://other.example.com ');
        self::assertSame('https://other.example.com', $project->getUrl());
    }

    public function testEmptyOrWhitespaceUrlIsNormalizedToNull(): void
    {
        self::assertNull(new Project('Kanbai', '')->getUrl());
        self::assertNull(new Project('Kanbai', '   ')->getUrl());

        $project = new Project('Kanbai', 'https://kanbai.example.com');
        $project->setUrl('');
        self::assertNull($project->getUrl());

        $project->setUrl('https://kanbai.example.com');
        $project->setUrl('   ');
        self::assertNull($project->getUrl());
    }

    public function testProjectIsActiveByDefault(): void
    {
        self::assertFalse(new Project('Kanbai')->isArchived());
    }

    public function testProjectCanBeArchivedAndReactivated(): void
    {
        $project = new Project('Kanbai');

        $project->archive();
        self::assertTrue($project->isArchived());

        // Archiving twice is harmless.
        $project->archive();
        self::assertTrue($project->isArchived());

        $project->reactivate();
        self::assertFalse($project->isArchived());

        // Reactivating an active project is harmless.
        $project->reactivate();
        self::assertFalse($project->isArchived());
    }

    public function testArchivingKeepsNameAndUrl(): void
    {
        $project = new Project('Kanbai', 'https://kanbai.example.com');

        $project->archive();

        self::assertSame('Kanbai', $project->getName());
        self::assertSame('https://kanbai.example.com', $project->getUrl());
    }

    public function testTimestampsAreSetAtCreationInUtc(): void
    {
        $before = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $project = new Project('Kanbai');
        $after = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $createdAt = $project->getCreatedAt();
        $updatedAt = $project->getUpdatedAt();

        self::assertSame('UTC', $createdAt->getTimezone()->getName());
        self::assertSame('UTC', $updatedAt->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $createdAt);
        self::assertLessThanOrEqual($after, $createdAt);
        self::assertGreaterThanOrEqual($createdAt, $updatedAt);
    }
}
