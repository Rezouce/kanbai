<?php

namespace App\Tests\Integration\Comment;

use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Comment\CommentDeletion;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CommentDeletionTest extends KernelTestCase
{
    use TestStorageDirectoryTrait;

    private EntityManagerInterface $entityManager;
    private AttachmentStorage $storage;
    private CommentDeletion $deletion;
    private Task $task;
    private Developer $author;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->storage = self::getContainer()->get(AttachmentStorage::class);
        $this->deletion = self::getContainer()->get(CommentDeletion::class);

        $this->author = new Developer('author@example.com', 'Author');
        $this->author->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $project = new Project('Kanbai');
        $team = new Team('Core');
        $type = new TaskType('Task 008 deletion type');
        $this->task = new Task('Fix the login page', $project, $team, $type, $this->author);
        foreach ([$this->author, $project, $team, $type, $this->task] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    private function newComment(string $text): Comment
    {
        $comment = new Comment($this->task, $this->author, ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]]);
        $this->entityManager->persist($comment);
        $this->entityManager->flush();

        return $comment;
    }

    public function testDeletingACommentDeletesItsAttachmentRowsAndFiles(): void
    {
        $comment = $this->newComment('With an image and a file');
        $image = $this->storage->storeForComment($comment, $this->author, 'screen.png', "\x89PNG\r\n\x1a\nfake");
        $file = $this->storage->storeForComment($comment, $this->author, 'logs.txt', 'some logs');
        $comment->editContent(['type' => 'doc', 'content' => [
            ['type' => 'image', 'attrs' => ['attachmentId' => $image->getId()]],
            ['type' => 'attachment', 'attrs' => ['attachmentId' => $file->getId()]],
        ]]);
        $this->entityManager->flush();

        $commentId = $comment->getId();
        $attachmentIds = [$image->getId(), $file->getId()];
        $paths = [$this->storage->path($image), $this->storage->path($file)];
        foreach ($paths as $path) {
            self::assertFileExists($path);
        }

        $this->deletion->delete($comment);
        $this->entityManager->clear();

        self::assertNull($this->entityManager->find(Comment::class, $commentId));
        foreach ($attachmentIds as $attachmentId) {
            self::assertNull($this->entityManager->find(Attachment::class, $attachmentId));
        }
        foreach ($paths as $path) {
            self::assertFileDoesNotExist($path);
        }
    }

    public function testOtherCommentsAndTaskAttachmentsAreUntouched(): void
    {
        $deleted = $this->newComment('to delete');
        $kept = $this->newComment('to keep');
        $this->storage->storeForComment($deleted, $this->author, 'gone.txt', 'gone');
        $keptCommentAttachment = $this->storage->storeForComment($kept, $this->author, 'kept.txt', 'kept');
        $direct = $this->storage->storeForTask($this->task, $this->author, 'direct.txt', 'direct');
        $description = $this->storage->storeForDescription($this->task, $this->author, 'description.png', 'description');
        $dod = $this->storage->storeForDod($this->task, $this->author, 'dod.txt', 'dod');
        $survivors = [$keptCommentAttachment, $direct, $description, $dod];
        $expected = [];
        foreach ($survivors as $attachment) {
            $expected[$attachment->getId()] = [$this->storage->path($attachment), $this->storage->read($attachment)];
        }

        $this->deletion->delete($deleted);
        $this->entityManager->clear();

        self::assertNotNull($this->entityManager->find(Comment::class, $kept->getId()));
        self::assertNotNull($this->entityManager->find(Task::class, $this->task->getId()));
        foreach ($expected as $id => [$path, $content]) {
            $attachment = $this->entityManager->find(Attachment::class, $id);
            self::assertNotNull($attachment, sprintf('Attachment %d must be kept.', $id));
            self::assertFileExists($path);
            self::assertSame($content, $this->storage->read($attachment));
        }
    }

    public function testDeletingACommentWithoutAttachments(): void
    {
        $comment = $this->newComment('plain text only');
        $commentId = $comment->getId();

        $this->deletion->delete($comment);
        $this->entityManager->clear();

        self::assertNull($this->entityManager->find(Comment::class, $commentId));
        self::assertNotNull($this->entityManager->find(Task::class, $this->task->getId()));
    }

    public function testDeletingAReloadedCommentAlsoDeletesItsFiles(): void
    {
        $comment = $this->newComment('reloaded');
        $attachment = $this->storage->storeForComment($comment, $this->author, 'a.bin', "\x00\x01");
        $path = $this->storage->path($attachment);
        $commentId = $comment->getId();
        $attachmentId = $attachment->getId();
        $this->entityManager->clear();

        $reloaded = $this->entityManager->find(Comment::class, $commentId);
        $this->deletion->delete($reloaded);
        $this->entityManager->clear();

        self::assertNull($this->entityManager->find(Attachment::class, $attachmentId));
        self::assertFileDoesNotExist($path);
    }
}
