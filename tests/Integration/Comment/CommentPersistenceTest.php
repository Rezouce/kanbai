<?php

namespace App\Tests\Integration\Comment;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Repository\CommentRepository;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CommentPersistenceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Task $task;
    private Developer $creator;
    private Developer $author;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $this->creator = $this->newDeveloper('creator@example.com', 'Creator');
        $this->author = $this->newDeveloper('author@example.com', 'Author');
        $this->task = $this->newTask('Fix the login page');
    }

    private function newDeveloper(string $email, string $name): Developer
    {
        $developer = new Developer($email, $name);
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    private function newTask(string $title): Task
    {
        $project = new Project('Kanbai '.$title);
        $team = new Team('Core '.$title);
        $type = new TaskType('Task 008 type '.$title);
        $this->entityManager->persist($project);
        $this->entityManager->persist($team);
        $this->entityManager->persist($type);
        $task = new Task($title, $project, $team, $type, $this->creator);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }

    /**
     * @return array<string, mixed>
     */
    private static function content(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }

    private function persistComment(string $text, ?Task $task = null, ?Developer $author = null): Comment
    {
        $comment = new Comment($task ?? $this->task, $author ?? $this->author, self::content($text));
        $this->entityManager->persist($comment);
        $this->entityManager->flush();

        return $comment;
    }

    private function reload(int $id): Comment
    {
        $this->entityManager->clear();
        $comment = $this->entityManager->find(Comment::class, $id);
        self::assertNotNull($comment);

        return $comment;
    }

    private function commentRows(int $taskId): int
    {
        $metadata = $this->entityManager->getClassMetadata(Comment::class);

        return (int) $this->entityManager->getConnection()->fetchOne(
            sprintf('SELECT COUNT(*) FROM %s WHERE %s = ?', $metadata->getTableName(), $metadata->getSingleAssociationJoinColumnName('task')),
            [$taskId],
        );
    }

    /**
     * @param list<Comment> $comments
     *
     * @return list<int|null>
     */
    private static function ids(array $comments): array
    {
        return array_map(static fn (Comment $comment): ?int => $comment->getId(), $comments);
    }

    public function testCommentKeepsItsTaskAuthorAndCreationDate(): void
    {
        $comment = $this->persistComment('Looks good to me');
        $createdAt = $comment->getCreatedAt();

        $reloaded = $this->reload($comment->getId());

        self::assertSame($this->task->getId(), $reloaded->getTask()->getId());
        self::assertSame($this->author->getId(), $reloaded->getAuthor()->getId());
        self::assertSame('author@example.com', $reloaded->getAuthor()->getEmail());
        self::assertEquals($createdAt, $reloaded->getCreatedAt());
        self::assertSame($createdAt->format('Y-m-d H:i:s.u'), $reloaded->getCreatedAt()->format('Y-m-d H:i:s.u'));
        self::assertSame('UTC', $reloaded->getCreatedAt()->getTimezone()->getName());
        self::assertSame(self::content('Looks good to me'), $reloaded->getContent());
    }

    public function testRichContentReferencingAttachmentsRoundTripsExactly(): void
    {
        $comment = $this->persistComment('placeholder');
        $image = Attachment::forComment($comment, $this->author, 'screen.png', 'image/png', 10, 'comment-content-key-1');
        $file = Attachment::forComment($comment, $this->author, 'logs.zip', 'application/zip', 20, 'comment-content-key-2');
        $this->entityManager->persist($image);
        $this->entityManager->persist($file);
        $this->entityManager->flush();

        // Images and files are referenced by attachment id: no binary data in the document.
        $content = [
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'See ', 'marks' => [['type' => 'italic']]],
                    ['type' => 'text', 'text' => 'the doc', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.com']]]],
                ]],
                ['type' => 'image', 'attrs' => ['attachmentId' => $image->getId(), 'alt' => 'Screenshot é 漢字']],
                ['type' => 'attachment', 'attrs' => ['attachmentId' => $file->getId(), 'name' => 'logs.zip']],
            ],
        ];
        $comment->editContent($content);
        $this->entityManager->flush();

        self::assertSame($content, $this->reload($comment->getId())->getContent());
    }

    public function testEditedContentIsPersistedAndOnlyUpdatedAtChanges(): void
    {
        $comment = $this->persistComment('First version');
        $id = $comment->getId();
        $createdAt = $comment->getCreatedAt();
        $updatedAt = $comment->getUpdatedAt();

        usleep(10_000);
        $comment->editContent(self::content('Second version'));
        $this->entityManager->flush();

        $reloaded = $this->reload($id);
        self::assertSame(self::content('Second version'), $reloaded->getContent());
        self::assertEquals($createdAt, $reloaded->getCreatedAt());
        self::assertGreaterThan($updatedAt, $reloaded->getUpdatedAt());
        self::assertSame($this->author->getId(), $reloaded->getAuthor()->getId());
    }

    public function testATaskCanHaveSeveralCommentsListedByCreationDate(): void
    {
        $bob = $this->newDeveloper('bob@example.com', 'Bob');
        $otherTask = $this->newTask('Other task');

        $first = $this->persistComment('first');
        $second = $this->persistComment('second', author: $bob);
        $third = $this->persistComment('third');
        $this->persistComment('elsewhere', $otherTask);

        // Make the creation order differ from the id order: "first" becomes the latest.
        $metadata = $this->entityManager->getClassMetadata(Comment::class);
        $this->entityManager->getConnection()->executeStatement(
            sprintf('UPDATE %s SET %s = ? WHERE id = ?', $metadata->getTableName(), $metadata->getColumnName('createdAt')),
            ['2999-01-01 00:00:00.000000+00', $first->getId()],
        );
        $this->entityManager->clear();

        $repository = $this->entityManager->getRepository(Comment::class);
        self::assertInstanceOf(CommentRepository::class, $repository);
        $task = $this->entityManager->find(Task::class, $this->task->getId());

        $comments = $repository->findByTask($task);

        self::assertSame([$second->getId(), $third->getId(), $first->getId()], self::ids($comments));
        self::assertSame($bob->getId(), $comments[0]->getAuthor()->getId());
    }

    public function testCommentsWithTheSameCreationDateAreOrderedById(): void
    {
        $first = $this->persistComment('first');
        $second = $this->persistComment('second');

        $metadata = $this->entityManager->getClassMetadata(Comment::class);
        $this->entityManager->getConnection()->executeStatement(
            sprintf('UPDATE %s SET %s = ? WHERE %s = ?', $metadata->getTableName(), $metadata->getColumnName('createdAt'), $metadata->getSingleAssociationJoinColumnName('task')),
            ['2026-01-01 00:00:00.000000+00', $this->task->getId()],
        );
        $this->entityManager->clear();

        $task = $this->entityManager->find(Task::class, $this->task->getId());
        $comments = $this->entityManager->getRepository(Comment::class)->findByTask($task);

        self::assertSame([$first->getId(), $second->getId()], self::ids($comments));
    }

    public function testATaskWithoutCommentsHasAnEmptyList(): void
    {
        self::assertSame([], $this->entityManager->getRepository(Comment::class)->findByTask($this->task));
    }

    public function testDeactivatedAuthorKeepsTheirComments(): void
    {
        $comment = $this->persistComment('hello');
        $this->author->deactivate();
        $this->entityManager->flush();

        $reloaded = $this->reload($comment->getId());

        self::assertSame($this->author->getId(), $reloaded->getAuthor()->getId());
        self::assertFalse($reloaded->getAuthor()->isActive());
    }

    public function testPhysicallyDeletedTaskIsRemovedWithItsCommentsButNotTheAuthors(): void
    {
        $this->persistComment('one');
        $this->persistComment('two');
        $otherTask = $this->newTask('Other task');
        $kept = $this->persistComment('kept', $otherTask);
        $taskId = $this->task->getId();

        $this->entityManager->remove($this->task);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(0, $this->commentRows($taskId));
        self::assertNotNull($this->entityManager->find(Comment::class, $kept->getId()));
        self::assertNotNull($this->entityManager->find(Developer::class, $this->author->getId()));
    }

    public function testDeletingTheAuthorOfACommentFails(): void
    {
        $this->persistComment('hello');

        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->entityManager->remove($this->author);
        $this->entityManager->flush();
    }

    public function testCommentMapping(): void
    {
        $metadata = $this->entityManager->getClassMetadata(Comment::class);

        self::assertSame(Types::JSON, $metadata->getTypeOfField('content'));
        self::assertFalse($metadata->isNullable('content'));
        foreach (['createdAt', 'updatedAt'] as $field) {
            self::assertSame(UtcDateTimeImmutableMicroType::NAME, $metadata->getTypeOfField($field), $field);
            self::assertFalse($metadata->isNullable($field), $field);
        }

        $expected = [
            'task' => [Task::class, 'CASCADE'],
            'author' => [Developer::class, 'RESTRICT'],
        ];
        foreach ($expected as $association => [$target, $onDelete]) {
            self::assertTrue($metadata->isSingleValuedAssociation($association), $association);
            self::assertSame($target, $metadata->getAssociationTargetClass($association), $association);
            $joinColumns = $metadata->getAssociationMapping($association)->joinColumns;
            self::assertCount(1, $joinColumns, $association);
            self::assertFalse($joinColumns[0]->nullable ?? true, sprintf('%s must be a non-nullable foreign key.', $association));
            self::assertSame($onDelete, strtoupper((string) $joinColumns[0]->onDelete), $association);
        }
    }
}
