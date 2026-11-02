<?php

namespace App\Tests\Unit\Blockage;

use App\Domain\Task\Exception\BlockCommentRequiredException;
use App\Domain\Task\Exception\TaskAlreadyBlockedException;
use App\Domain\Task\Exception\TaskNotBlockedException;
use App\Domain\Task\TaskStatus;
use App\Entity\Blockage;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TaskBlockageTest extends TestCase
{
    private Task $task;
    private Developer $alice;
    private Developer $bob;

    protected function setUp(): void
    {
        $creator = new Developer('creator@example.com', 'Creator');
        $this->task = new Task('Fix the login page', new Project('Kanbai'), new Team('Core'), new TaskType('Bugfix'), $creator);
        $this->alice = new Developer('alice@example.com', 'Alice');
        $this->bob = new Developer('bob@example.com', 'Bob');
    }

    public function testNewTaskIsNotBlockedAndHasNoBlockageHistory(): void
    {
        self::assertFalse($this->task->isBlocked());
        self::assertNull($this->task->getCurrentBlockage());
        self::assertSame([], $this->task->getBlockages());
    }

    public function testBlockRecordsAnActiveBlockageWithAuthorCommentAndUtcDate(): void
    {
        $before = new \DateTimeImmutable();
        $blockage = $this->task->block($this->alice, 'Waiting for the API key');
        $after = new \DateTimeImmutable();

        self::assertInstanceOf(Blockage::class, $blockage);
        self::assertNull($blockage->getId());
        self::assertSame($this->task, $blockage->getTask());
        self::assertSame($this->alice, $blockage->getBlockedBy());
        self::assertSame('Waiting for the API key', $blockage->getComment());
        self::assertSame('UTC', $blockage->getBlockedAt()->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $blockage->getBlockedAt());
        self::assertLessThanOrEqual($after, $blockage->getBlockedAt());
        self::assertNull($blockage->getUnblockedBy());
        self::assertNull($blockage->getUnblockedAt());
        self::assertTrue($blockage->isActive());
    }

    public function testBlockMarksTheTaskBlockedAndExposesTheCurrentBlockage(): void
    {
        $blockage = $this->task->block($this->alice, 'Waiting for the API key');

        self::assertTrue($this->task->isBlocked());
        self::assertSame($blockage, $this->task->getCurrentBlockage());
        self::assertSame([$blockage], $this->task->getBlockages());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blankComments(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => ['   '];
        yield 'whitespace characters' => [" \n\t\r "];
    }

    #[DataProvider('blankComments')]
    public function testBlockRequiresANonBlankComment(string $comment): void
    {
        try {
            $this->task->block($this->alice, $comment);
            self::fail('Blocking without a comment must be refused.');
        } catch (BlockCommentRequiredException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
        }

        self::assertFalse($this->task->isBlocked());
        self::assertNull($this->task->getCurrentBlockage());
        self::assertSame([], $this->task->getBlockages());
    }

    public function testBlockingAnAlreadyBlockedTaskIsRefusedAndKeepsTheCurrentBlockage(): void
    {
        $blockage = $this->task->block($this->alice, 'Waiting for the API key');

        try {
            $this->task->block($this->bob, 'Another reason');
            self::fail('Blocking an already blocked task must be refused.');
        } catch (TaskAlreadyBlockedException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
        }

        self::assertTrue($this->task->isBlocked());
        self::assertSame($blockage, $this->task->getCurrentBlockage());
        self::assertSame([$blockage], $this->task->getBlockages());
        self::assertSame($this->alice, $blockage->getBlockedBy());
        self::assertSame('Waiting for the API key', $blockage->getComment());
    }

    public function testUnblockClosesTheCurrentBlockageAndKeepsItInTheHistory(): void
    {
        $blockage = $this->task->block($this->alice, 'Waiting for the API key');

        $before = new \DateTimeImmutable();
        $closed = $this->task->unblock($this->bob);
        $after = new \DateTimeImmutable();

        self::assertSame($blockage, $closed);
        self::assertFalse($this->task->isBlocked());
        self::assertNull($this->task->getCurrentBlockage());
        self::assertSame([$blockage], $this->task->getBlockages());

        self::assertFalse($blockage->isActive());
        self::assertSame($this->bob, $blockage->getUnblockedBy());
        self::assertNotNull($blockage->getUnblockedAt());
        self::assertSame('UTC', $blockage->getUnblockedAt()->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $blockage->getUnblockedAt());
        // Small tolerance: the unblocking date may be shifted by a microsecond to stay strictly after the blocking date.
        self::assertLessThanOrEqual($after->modify('+1 millisecond'), $blockage->getUnblockedAt());
        self::assertGreaterThan($blockage->getBlockedAt(), $blockage->getUnblockedAt());

        // Blocking data is not altered by the unblocking.
        self::assertSame($this->alice, $blockage->getBlockedBy());
        self::assertSame('Waiting for the API key', $blockage->getComment());
    }

    public function testUnblockingANonBlockedTaskIsRefused(): void
    {
        $this->expectException(TaskNotBlockedException::class);

        $this->task->unblock($this->alice);
    }

    public function testUnblockingTwiceIsRefusedAndKeepsTheFirstUnblocking(): void
    {
        $blockage = $this->task->block($this->alice, 'Waiting for the API key');
        $this->task->unblock($this->bob);
        $unblockedAt = $blockage->getUnblockedAt();

        try {
            $this->task->unblock($this->alice);
            self::fail('Unblocking a task that is no longer blocked must be refused.');
        } catch (TaskNotBlockedException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
        }

        self::assertSame($this->bob, $blockage->getUnblockedBy());
        self::assertSame($unblockedAt, $blockage->getUnblockedAt());
        self::assertSame([$blockage], $this->task->getBlockages());
    }

    public function testSeveralCyclesAreKeptInChronologicalOrderWithTheirOwnAuthorsAndDates(): void
    {
        $first = $this->task->block($this->alice, 'Waiting for the API key');
        $this->task->unblock($this->bob);
        $second = $this->task->block($this->bob, 'Production incident');
        $this->task->unblock($this->alice);

        self::assertNotSame($first, $second);
        self::assertSame([$first, $second], $this->task->getBlockages());
        self::assertFalse($this->task->isBlocked());
        self::assertNull($this->task->getCurrentBlockage());

        self::assertSame($this->alice, $first->getBlockedBy());
        self::assertSame($this->bob, $first->getUnblockedBy());
        self::assertSame('Waiting for the API key', $first->getComment());
        self::assertSame($this->bob, $second->getBlockedBy());
        self::assertSame($this->alice, $second->getUnblockedBy());
        self::assertSame('Production incident', $second->getComment());

        self::assertFalse($first->isActive());
        self::assertFalse($second->isActive());
        self::assertGreaterThan($first->getBlockedAt(), $first->getUnblockedAt());
        self::assertGreaterThanOrEqual($first->getUnblockedAt(), $second->getBlockedAt());
        self::assertGreaterThan($first->getBlockedAt(), $second->getBlockedAt());
        self::assertGreaterThan($second->getBlockedAt(), $second->getUnblockedAt());
    }

    public function testTheCurrentBlockageIsTheLatestCycleWhileOlderCyclesAreKept(): void
    {
        $first = $this->task->block($this->alice, 'Waiting for the API key');
        $this->task->unblock($this->alice);
        $second = $this->task->block($this->bob, 'Production incident');

        self::assertTrue($this->task->isBlocked());
        self::assertSame($second, $this->task->getCurrentBlockage());
        self::assertTrue($second->isActive());
        self::assertSame([$first, $second], $this->task->getBlockages());
        self::assertFalse($first->isActive());
    }

    public function testBlockingAndUnblockingDoNotChangeTheStatus(): void
    {
        $status = $this->task->getStatus();
        self::assertSame(TaskStatus::ToDo, $status);

        $this->task->block($this->alice, 'Waiting for the API key');
        self::assertSame($status, $this->task->getStatus());

        $this->task->unblock($this->alice);
        self::assertSame($status, $this->task->getStatus());
    }
}
