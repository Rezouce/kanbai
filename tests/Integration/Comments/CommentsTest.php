<?php

namespace App\Tests\Integration\Comments;

use App\Domain\Attachment\AttachmentContext;
use App\Domain\Comment\Exception\EmptyCommentException;
use App\Domain\Comment\Exception\NotCommentAuthorException;
use App\Domain\RichText\Exception\InvalidRichTextException;
use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Comment\Comments;
use App\Service\Task\ReadyForWork;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 030: comments use case, App\Service\Comment\Comments.
 *
 * - add(Task $task, Developer $author, array $content): Comment
 *   persisted and flushed; any developer, also on a blocked task or a task in an active sprint.
 * - edit(Comment $comment, Developer $developer, array $content): void
 *   flushed, updatedAt refreshed, createdAt unchanged.
 * - delete(Comment $comment, Developer $developer): void
 *   through App\Service\Comment\CommentDeletion (attachment rows and files deleted).
 * - addAttachment(Comment $comment, Developer $developer, \SplFileInfo $file, string $originalName, bool $anonymized): Attachment
 *   stored with AttachmentStorage::storeForComment() (context "comment").
 *
 * Errors:
 * - App\Domain\Comment\Exception\NotCommentAuthorException (\DomainException): edit, delete or
 *   addAttachment by someone else than the author; nothing changes.
 * - App\Domain\Comment\Exception\EmptyCommentException (\DomainException): add / edit with a
 *   document without any non-whitespace text nor image/attachment node; nothing changes.
 * - App\Domain\RichText\Exception\InvalidRichTextException (TASK 027): content refused by
 *   App\Service\RichText\RichTextValidator with context AttachmentContext::Comment and the comment
 *   (null when adding): an image/attachment node may only reference an attachment of that very
 *   comment. Nothing changes.
 * - addAttachment with $anonymized false: a \DomainException (the exception of TASK 029 for an
 *   unconfirmed anonymization), nothing stored.
 *
 * Comments never change the approvals (no App\Service\Task\ApprovalReset).
 */
final class CommentsTest extends KernelTestCase
{
    use TestStorageDirectoryTrait;

    /** 1x1 transparent PNG. */
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82";

    private EntityManagerInterface $entityManager;
    private Comments $comments;
    private AttachmentStorage $storage;
    private Developer $alice;
    private Developer $bob;
    private Developer $carol;
    private Team $team;
    private Task $task;
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->comments = self::getContainer()->get(Comments::class);
        $this->storage = self::getContainer()->get(AttachmentStorage::class);

        $suffix = bin2hex(random_bytes(4));
        $this->alice = $this->newDeveloper('alice@example.com', 'Alice');
        $this->bob = $this->newDeveloper('bob@example.com', 'Bob');
        $this->carol = $this->newDeveloper('carol@example.com', 'Carol');
        $project = new Project('Comments '.$suffix);
        $this->team = new Team('Comments team '.$suffix);
        $type = new TaskType('Comments type '.$suffix);
        $association = new TeamTaskType($this->team, $type);
        $association->changeRequiredApprovals(1);
        $this->task = new Task('Fix the login page', $project, $this->team, $type, $this->alice);
        foreach ([$project, $this->team, $type, $association, $this->task] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            @unlink($path);
        }
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- add

    public function testAnyDeveloperAddsACommentToATask(): void
    {
        $content = self::doc('Looks good to me');

        $comment = $this->comments->add($this->task, $this->carol, $content);

        self::assertNotNull($comment->getId());
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Comment::class, $comment->getId());
        self::assertNotNull($reloaded);
        self::assertSame($this->task->getId(), $reloaded->getTask()->getId());
        self::assertSame($this->carol->getId(), $reloaded->getAuthor()->getId());
        self::assertSame($content, $reloaded->getContent());
        self::assertEquals($reloaded->getCreatedAt(), $reloaded->getUpdatedAt());
    }

    public function testACommentCanBeAddedToABlockedTask(): void
    {
        $this->task->block($this->bob, 'Waiting for the API');
        $this->entityManager->flush();

        $comment = $this->comments->add($this->task, $this->carol, self::doc('Any news?'));

        self::assertNotNull($comment->getId());
        self::assertSame(1, $this->countComments());
        self::assertTrue($this->reloadTask()->isBlocked());
    }

    public function testACommentCanBeAddedToATaskInAnActiveSprint(): void
    {
        $sprint = new Sprint($this->team, 1, 'Sprint 1');
        $this->entityManager->persist($sprint);
        $this->entityManager->persist(SprintOccurrence::planned($sprint, $this->task, null));
        $this->entityManager->flush();
        self::assertTrue($sprint->isActive());

        $comment = $this->comments->add($this->task, $this->carol, self::doc('Started'));

        self::assertNotNull($comment->getId());
        self::assertSame(1, $this->countComments());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function emptyDocuments(): iterable
    {
        yield 'no content' => [['type' => 'doc', 'content' => []]];
        yield 'empty paragraph (empty TipTap editor)' => [['type' => 'doc', 'content' => [['type' => 'paragraph']]]];
        yield 'whitespace only' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => "  \n "]]]]]];
    }

    /**
     * @param array<string, mixed> $content
     */
    #[DataProvider('emptyDocuments')]
    public function testAnEmptyCommentIsRefused(array $content): void
    {
        try {
            $this->comments->add($this->task, $this->carol, $content);
            self::fail('An empty comment must be refused.');
        } catch (EmptyCommentException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
        }

        self::assertSame(0, $this->countComments());
    }

    public function testInvalidRichTextIsRefused(): void
    {
        $this->expectException(InvalidRichTextException::class);

        try {
            $this->comments->add($this->task, $this->carol, ['type' => 'doc', 'content' => [
                ['type' => 'script', 'content' => [['type' => 'text', 'text' => 'alert(1)']]],
            ]]);
        } finally {
            self::assertSame(0, $this->countComments());
        }
    }

    public function testANewCommentCannotReferenceTheAttachmentOfAnotherComment(): void
    {
        $other = $this->comments->add($this->task, $this->carol, self::doc('With a screenshot'));
        $image = $this->comments->addAttachment($other, $this->carol, $this->temporaryFile(self::PNG), 'screen.png', true);

        $this->expectException(InvalidRichTextException::class);

        try {
            $this->comments->add($this->task, $this->carol, self::docWithImage('Same screenshot', $image));
        } finally {
            self::assertSame(1, $this->countComments());
        }
    }

    public function testAddingACommentDoesNotChangeTheApprovals(): void
    {
        $this->task->approve($this->bob);
        $this->entityManager->flush();
        $readyForWork = self::getContainer()->get(ReadyForWork::class);
        self::assertTrue($readyForWork->isReady($this->task));

        $comment = $this->comments->add($this->task, $this->carol, self::doc('A remark'));
        $this->comments->addAttachment($comment, $this->carol, $this->temporaryFile('some logs'), 'logs.txt', true);

        $task = $this->reloadTask();
        self::assertSame(1, $task->countApprovals());
        self::assertSame([$this->bob->getId()], array_map(static fn (Developer $developer): ?int => $developer->getId(), $task->getApprovers()));
        self::assertTrue($readyForWork->isReady($task));
    }

    // ---------------------------------------------------------------- attachments

    public function testTheAuthorAddsAnAttachmentToTheirComment(): void
    {
        $comment = $this->comments->add($this->task, $this->carol, self::doc('See the logs'));

        $attachment = $this->comments->addAttachment($comment, $this->carol, $this->temporaryFile('some logs'), 'logs.txt', true);

        self::assertNotNull($attachment->getId());
        self::assertSame(AttachmentContext::Comment, $attachment->getContext());
        self::assertSame($comment, $attachment->getComment());
        self::assertSame($this->task, $attachment->getTask());
        self::assertSame($this->carol, $attachment->getUploadedBy());
        self::assertSame('logs.txt', $attachment->getOriginalName());
        self::assertSame(9, $attachment->getSize());
        self::assertSame('some logs', $this->storage->read($attachment));
    }

    public function testOnlyTheAuthorAddsAttachmentsToAComment(): void
    {
        $comment = $this->comments->add($this->task, $this->carol, self::doc('See the logs'));

        try {
            $this->comments->addAttachment($comment, $this->bob, $this->temporaryFile('some logs'), 'logs.txt', true);
            self::fail('Only the author may add attachments to a comment.');
        } catch (NotCommentAuthorException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
        }

        self::assertSame(0, $this->countAttachments());
    }

    public function testAnAttachmentRequiresTheAnonymizationConfirmation(): void
    {
        $comment = $this->comments->add($this->task, $this->carol, self::doc('See the logs'));

        $this->expectException(\DomainException::class);

        try {
            $this->comments->addAttachment($comment, $this->carol, $this->temporaryFile('some logs'), 'logs.txt', false);
        } finally {
            self::assertSame(0, $this->countAttachments());
        }
    }

    // ---------------------------------------------------------------- edit

    public function testTheAuthorEditsTheirComment(): void
    {
        $comment = $this->comments->add($this->task, $this->carol, self::doc('First version'));
        $createdAt = $comment->getCreatedAt();
        $updatedAt = $comment->getUpdatedAt();
        $content = self::doc('Second version');

        $this->comments->edit($comment, $this->carol, $content);

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Comment::class, $comment->getId());
        self::assertNotNull($reloaded);
        self::assertSame($content, $reloaded->getContent());
        self::assertEquals($createdAt, $reloaded->getCreatedAt());
        self::assertGreaterThan($updatedAt, $reloaded->getUpdatedAt());
    }

    public function testOnlyTheAuthorEditsAComment(): void
    {
        $original = self::doc('Mine');
        $comment = $this->comments->add($this->task, $this->carol, $original);

        try {
            $this->comments->edit($comment, $this->alice, self::doc('Hijacked'));
            self::fail('Only the author may edit a comment.');
        } catch (NotCommentAuthorException) {
        }

        $this->entityManager->clear();
        self::assertSame($original, $this->entityManager->find(Comment::class, $comment->getId())?->getContent());
    }

    public function testAnEditCannotEmptyTheComment(): void
    {
        $original = self::doc('Mine');
        $comment = $this->comments->add($this->task, $this->carol, $original);

        try {
            $this->comments->edit($comment, $this->carol, ['type' => 'doc', 'content' => [['type' => 'paragraph']]]);
            self::fail('An empty comment must be refused.');
        } catch (EmptyCommentException) {
        }

        $this->entityManager->clear();
        self::assertSame($original, $this->entityManager->find(Comment::class, $comment->getId())?->getContent());
    }

    public function testAnEditMayReferenceTheCommentsOwnAttachments(): void
    {
        $comment = $this->comments->add($this->task, $this->carol, self::doc('Screenshot below'));
        $image = $this->comments->addAttachment($comment, $this->carol, $this->temporaryFile(self::PNG), 'screen.png', true);
        $file = $this->comments->addAttachment($comment, $this->carol, $this->temporaryFile('some logs'), 'logs.txt', true);
        $content = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Screenshot below']]],
            ['type' => 'image', 'attrs' => ['attachmentId' => $image->getId()]],
            ['type' => 'attachment', 'attrs' => ['attachmentId' => $file->getId(), 'name' => 'logs.txt']],
        ]];

        $this->comments->edit($comment, $this->carol, $content);

        $this->entityManager->clear();
        self::assertSame($content, $this->entityManager->find(Comment::class, $comment->getId())?->getContent());
    }

    public function testAnImageAloneIsNotAnEmptyComment(): void
    {
        $comment = $this->comments->add($this->task, $this->carol, self::doc('Placeholder'));
        $image = $this->comments->addAttachment($comment, $this->carol, $this->temporaryFile(self::PNG), 'screen.png', true);
        $content = ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['attachmentId' => $image->getId()]]]];

        $this->comments->edit($comment, $this->carol, $content);

        $this->entityManager->clear();
        self::assertSame($content, $this->entityManager->find(Comment::class, $comment->getId())?->getContent());
    }

    public function testAnEditCannotReferenceTheAttachmentOfAnotherComment(): void
    {
        $other = $this->comments->add($this->task, $this->carol, self::doc('Other'));
        $image = $this->comments->addAttachment($other, $this->carol, $this->temporaryFile(self::PNG), 'screen.png', true);
        $original = self::doc('Mine');
        $comment = $this->comments->add($this->task, $this->carol, $original);

        try {
            $this->comments->edit($comment, $this->carol, self::docWithImage('Stolen', $image));
            self::fail('A comment may only reference its own attachments.');
        } catch (InvalidRichTextException) {
        }

        $this->entityManager->clear();
        self::assertSame($original, $this->entityManager->find(Comment::class, $comment->getId())?->getContent());
    }

    public function testAnEditCannotReferenceAnAttachmentOfTheTaskDescription(): void
    {
        $image = $this->storage->storeForDescription($this->task, $this->alice, 'screen.png', self::PNG);
        $original = self::doc('Mine');
        $comment = $this->comments->add($this->task, $this->carol, $original);

        try {
            $this->comments->edit($comment, $this->carol, self::docWithImage('Description image', $image));
            self::fail('A comment may only reference its own attachments.');
        } catch (InvalidRichTextException) {
        }

        $this->entityManager->clear();
        self::assertSame($original, $this->entityManager->find(Comment::class, $comment->getId())?->getContent());
    }

    public function testAttachmentsNoLongerReferencedAreKept(): void
    {
        $comment = $this->comments->add($this->task, $this->carol, self::doc('Screenshot below'));
        $image = $this->comments->addAttachment($comment, $this->carol, $this->temporaryFile(self::PNG), 'screen.png', true);
        $this->comments->edit($comment, $this->carol, self::docWithImage('Screenshot below', $image));
        $path = $this->storage->path($image);

        $this->comments->edit($comment, $this->carol, self::doc('No more screenshot'));

        $this->entityManager->clear();
        self::assertNotNull($this->entityManager->find(Attachment::class, $image->getId()));
        self::assertFileExists($path);
    }

    // ---------------------------------------------------------------- delete

    public function testTheAuthorDeletesTheirCommentWithItsAttachments(): void
    {
        $comment = $this->comments->add($this->task, $this->carol, self::doc('Screenshot below'));
        $image = $this->comments->addAttachment($comment, $this->carol, $this->temporaryFile(self::PNG), 'screen.png', true);
        $file = $this->comments->addAttachment($comment, $this->carol, $this->temporaryFile('some logs'), 'logs.txt', true);
        $this->comments->edit($comment, $this->carol, self::docWithImage('Screenshot below', $image));
        $kept = $this->comments->add($this->task, $this->bob, self::doc('Another comment'));
        $commentId = $comment->getId();
        $attachmentIds = [$image->getId(), $file->getId()];
        $paths = [$this->storage->path($image), $this->storage->path($file)];

        $this->comments->delete($comment, $this->carol);

        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(Comment::class, $commentId));
        foreach ($attachmentIds as $attachmentId) {
            self::assertNull($this->entityManager->find(Attachment::class, $attachmentId));
        }
        foreach ($paths as $path) {
            self::assertFileDoesNotExist($path);
        }
        self::assertNotNull($this->entityManager->find(Comment::class, $kept->getId()));
        self::assertNotNull($this->entityManager->find(Task::class, $this->task->getId()));
    }

    public function testOnlyTheAuthorDeletesAComment(): void
    {
        $comment = $this->comments->add($this->task, $this->carol, self::doc('Mine'));
        $attachment = $this->comments->addAttachment($comment, $this->carol, $this->temporaryFile('some logs'), 'logs.txt', true);
        $path = $this->storage->path($attachment);

        try {
            // Not even the task creator.
            $this->comments->delete($comment, $this->alice);
            self::fail('Only the author may delete a comment.');
        } catch (NotCommentAuthorException) {
        }

        $this->entityManager->clear();
        self::assertNotNull($this->entityManager->find(Comment::class, $comment->getId()));
        self::assertNotNull($this->entityManager->find(Attachment::class, $attachment->getId()));
        self::assertFileExists($path);
    }

    public function testDeletingACommentDoesNotChangeTheApprovals(): void
    {
        $this->task->approve($this->bob);
        $this->entityManager->flush();
        $comment = $this->comments->add($this->task, $this->carol, self::doc('A remark'));
        $this->comments->addAttachment($comment, $this->carol, $this->temporaryFile('some logs'), 'logs.txt', true);

        $this->comments->delete($comment, $this->carol);

        $task = $this->reloadTask();
        self::assertSame(1, $task->countApprovals());
        self::assertTrue(self::getContainer()->get(ReadyForWork::class)->isReady($task));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<string, mixed>
     */
    private static function doc(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function docWithImage(string $text, Attachment $image): array
    {
        return ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]],
            ['type' => 'image', 'attrs' => ['attachmentId' => $image->getId()]],
        ]];
    }

    private function newDeveloper(string $email, string $name): Developer
    {
        $developer = new Developer($email, $name);
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    private function temporaryFile(string $content): \SplFileInfo
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-comment-');
        self::assertNotFalse($path);
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return new \SplFileInfo($path);
    }

    private function reloadTask(): Task
    {
        $this->entityManager->clear();
        $task = $this->entityManager->find(Task::class, $this->task->getId());
        self::assertNotNull($task);

        return $task;
    }

    private function countComments(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM comment WHERE task_id = ?', [$this->task->getId()]);
    }

    private function countAttachments(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM attachment WHERE task_id = ?', [$this->task->getId()]);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
