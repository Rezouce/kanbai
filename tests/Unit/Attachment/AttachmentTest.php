<?php

namespace App\Tests\Unit\Attachment;

use App\Domain\Attachment\AttachmentContext;
use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use PHPUnit\Framework\TestCase;

final class AttachmentTest extends TestCase
{
    private Task $task;
    private Developer $uploader;

    protected function setUp(): void
    {
        $creator = new Developer('creator@example.com', 'Creator');
        $this->task = new Task('Fix the login page', new Project('Kanbai'), new Team('Core'), new TaskType('Bugfix'), $creator);
        $this->uploader = new Developer('uploader@example.com', 'Uploader');
    }

    public function testContextsAreBackedByStableValues(): void
    {
        self::assertSame(
            ['task', 'description', 'dod', 'comment'],
            array_map(static fn (AttachmentContext $context): string => $context->value, AttachmentContext::cases()),
        );
        self::assertSame(
            [AttachmentContext::Task, AttachmentContext::Description, AttachmentContext::Dod, AttachmentContext::Comment],
            AttachmentContext::cases(),
        );
    }

    /**
     * @return iterable<string, array{string, AttachmentContext}>
     */
    public static function taskLevelFactories(): iterable
    {
        yield 'direct task attachment' => ['forTask', AttachmentContext::Task];
        yield 'description' => ['forDescription', AttachmentContext::Description];
        yield 'dod' => ['forDod', AttachmentContext::Dod];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('taskLevelFactories')]
    public function testTaskLevelFactoriesSetTheContextAndNoComment(string $factory, AttachmentContext $expectedContext): void
    {
        $before = new \DateTimeImmutable();
        /** @var Attachment $attachment */
        $attachment = Attachment::$factory($this->task, $this->uploader, 'spec.pdf', 'application/pdf', 1234, 'key-'.$factory);

        self::assertNull($attachment->getId());
        self::assertSame($this->task, $attachment->getTask());
        self::assertSame($expectedContext, $attachment->getContext());
        self::assertNull($attachment->getComment());
        self::assertSame($this->uploader, $attachment->getUploadedBy());
        self::assertSame('spec.pdf', $attachment->getOriginalName());
        self::assertSame('application/pdf', $attachment->getMimeType());
        self::assertSame(1234, $attachment->getSize());
        self::assertSame('key-'.$factory, $attachment->getStorageKey());
        self::assertSame('UTC', $attachment->getCreatedAt()->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $attachment->getCreatedAt());
    }

    public function testCommentAttachmentBelongsToTheCommentAndItsTask(): void
    {
        $comment = new Comment($this->task, $this->uploader, ['type' => 'doc', 'content' => []]);

        $attachment = Attachment::forComment($comment, $this->uploader, 'screenshot.png', 'image/png', 42, 'key-comment');

        self::assertSame(AttachmentContext::Comment, $attachment->getContext());
        self::assertSame($comment, $attachment->getComment());
        self::assertSame($this->task, $attachment->getTask());
        self::assertSame('screenshot.png', $attachment->getOriginalName());
        self::assertSame('image/png', $attachment->getMimeType());
        self::assertSame(42, $attachment->getSize());
        self::assertSame('key-comment', $attachment->getStorageKey());
    }

    public function testEmptyFileIsAllowed(): void
    {
        $attachment = Attachment::forTask($this->task, $this->uploader, 'empty', 'application/octet-stream', 0, 'key-empty');

        self::assertSame(0, $attachment->getSize());
    }

    public function testSizeAboveThirtyTwoBitsIsAllowed(): void
    {
        $attachment = Attachment::forTask($this->task, $this->uploader, 'dump.bin', 'application/octet-stream', 5_000_000_000, 'key-big');

        self::assertSame(5_000_000_000, $attachment->getSize());
    }

    public function testAttachmentsAreOnlyCreatedThroughTheNamedConstructors(): void
    {
        $constructor = new \ReflectionClass(Attachment::class)->getConstructor();

        self::assertNotNull($constructor);
        self::assertFalse($constructor->isPublic(), 'The context/comment pair must be set by the named constructors only.');
    }

    public function testAnAttachmentCannotBeMovedToAnotherContextOrComment(): void
    {
        foreach (['setTask', 'setContext', 'setComment', 'setStorageKey', 'setUploadedBy'] as $method) {
            self::assertFalse(method_exists(Attachment::class, $method), sprintf('Attachment must not expose %s().', $method));
        }
    }
}
