<?php

namespace App\Tests\Integration\Attachment;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Domain\Attachment\AttachmentContext;
use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Repository\AttachmentRepository;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Attachment rows only (no file is written: storage keys are fake here).
 */
final class AttachmentPersistenceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Task $task;
    private Developer $uploader;
    private int $keySequence = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $creator = $this->newDeveloper('creator@example.com', 'Creator');
        $this->uploader = $this->newDeveloper('uploader@example.com', 'Uploader');
        $this->task = $this->newTask('Fix the login page', $creator);
    }

    private function newDeveloper(string $email, string $name): Developer
    {
        $developer = new Developer($email, $name);
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    private function newTask(string $title, Developer $creator): Task
    {
        $project = new Project('Kanbai '.$title);
        $team = new Team('Core '.$title);
        $type = new TaskType('Task 008 type '.$title);
        $this->entityManager->persist($project);
        $this->entityManager->persist($team);
        $this->entityManager->persist($type);
        $task = new Task($title, $project, $team, $type, $creator);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }

    private function newComment(Task $task): Comment
    {
        $comment = new Comment($task, $this->uploader, ['type' => 'doc', 'content' => []]);
        $this->entityManager->persist($comment);
        $this->entityManager->flush();

        return $comment;
    }

    private function key(): string
    {
        return sprintf('fake-key-%d-%s', ++$this->keySequence, bin2hex(random_bytes(4)));
    }

    private function persist(Attachment $attachment): Attachment
    {
        $this->entityManager->persist($attachment);
        $this->entityManager->flush();

        return $attachment;
    }

    private function countAttachments(string $column, int $id): int
    {
        $metadata = $this->entityManager->getClassMetadata(Attachment::class);

        return (int) $this->entityManager->getConnection()->fetchOne(
            sprintf('SELECT COUNT(*) FROM %s WHERE %s = ?', $metadata->getTableName(), $column),
            [$id],
        );
    }

    private function taskColumn(): string
    {
        return $this->entityManager->getClassMetadata(Attachment::class)->getSingleAssociationJoinColumnName('task');
    }

    /**
     * @return list<int|null>
     */
    private static function ids(array $attachments): array
    {
        return array_map(static fn (Attachment $attachment): ?int => $attachment->getId(), $attachments);
    }

    public function testAllFieldsArePersisted(): void
    {
        $attachment = $this->persist(Attachment::forDod($this->task, $this->uploader, 'Cahier des charges é.pdf', 'application/pdf', 5_000_000_000, 'opaque-key-1'));
        $createdAt = $attachment->getCreatedAt();

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Attachment::class, $attachment->getId());

        self::assertNotNull($reloaded);
        self::assertSame($this->task->getId(), $reloaded->getTask()->getId());
        self::assertSame(AttachmentContext::Dod, $reloaded->getContext());
        self::assertNull($reloaded->getComment());
        self::assertSame($this->uploader->getId(), $reloaded->getUploadedBy()->getId());
        self::assertSame('Cahier des charges é.pdf', $reloaded->getOriginalName());
        self::assertSame('application/pdf', $reloaded->getMimeType());
        self::assertSame(5_000_000_000, $reloaded->getSize());
        self::assertSame('opaque-key-1', $reloaded->getStorageKey());
        self::assertEquals($createdAt, $reloaded->getCreatedAt());
        self::assertSame('UTC', $reloaded->getCreatedAt()->getTimezone()->getName());
    }

    public function testCommentAttachmentKeepsItsComment(): void
    {
        $comment = $this->newComment($this->task);
        $attachment = $this->persist(Attachment::forComment($comment, $this->uploader, 'shot.png', 'image/png', 10, $this->key()));

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Attachment::class, $attachment->getId());

        self::assertSame(AttachmentContext::Comment, $reloaded->getContext());
        self::assertSame($comment->getId(), $reloaded->getComment()?->getId());
        self::assertSame($this->task->getId(), $reloaded->getTask()->getId());
    }

    public function testContextIsStoredAsItsEnumValue(): void
    {
        $attachment = $this->persist(Attachment::forDescription($this->task, $this->uploader, 'a.txt', 'text/plain', 1, $this->key()));
        $metadata = $this->entityManager->getClassMetadata(Attachment::class);

        $stored = $this->entityManager->getConnection()->fetchOne(
            sprintf('SELECT %s FROM %s WHERE id = ?', $metadata->getColumnName('context'), $metadata->getTableName()),
            [$attachment->getId()],
        );

        self::assertSame('description', $stored);
    }

    public function testStorageKeyIsUniqueAtDatabaseLevel(): void
    {
        $this->persist(Attachment::forTask($this->task, $this->uploader, 'a.txt', 'text/plain', 1, 'duplicated-key'));

        $this->expectException(UniqueConstraintViolationException::class);

        $this->persist(Attachment::forTask($this->task, $this->uploader, 'b.txt', 'text/plain', 1, 'duplicated-key'));
    }

    public function testFindByCommentReturnsOnlyThatCommentsAttachmentsInCreationOrder(): void
    {
        $comment = $this->newComment($this->task);
        $otherComment = $this->newComment($this->task);

        $first = $this->persist(Attachment::forComment($comment, $this->uploader, 'first.txt', 'text/plain', 1, $this->key()));
        $this->persist(Attachment::forComment($otherComment, $this->uploader, 'other.txt', 'text/plain', 1, $this->key()));
        $this->persist(Attachment::forTask($this->task, $this->uploader, 'direct.txt', 'text/plain', 1, $this->key()));
        $second = $this->persist(Attachment::forComment($comment, $this->uploader, 'second.txt', 'text/plain', 1, $this->key()));

        $this->entityManager->clear();
        $reloadedComment = $this->entityManager->find(Comment::class, $comment->getId());

        $repository = $this->entityManager->getRepository(Attachment::class);
        self::assertInstanceOf(AttachmentRepository::class, $repository);
        $found = $repository->findByComment($reloadedComment);

        self::assertSame([$first->getId(), $second->getId()], self::ids($found));
    }

    public function testPhysicallyDeletedTaskIsRemovedWithItsAttachmentRowsButNotTheUploader(): void
    {
        $comment = $this->newComment($this->task);
        $this->persist(Attachment::forTask($this->task, $this->uploader, 'a.txt', 'text/plain', 1, $this->key()));
        $this->persist(Attachment::forDescription($this->task, $this->uploader, 'b.txt', 'text/plain', 1, $this->key()));
        $this->persist(Attachment::forComment($comment, $this->uploader, 'c.txt', 'text/plain', 1, $this->key()));
        $otherTask = $this->newTask('Other task', $this->uploader);
        $kept = $this->persist(Attachment::forTask($otherTask, $this->uploader, 'kept.txt', 'text/plain', 1, $this->key()));
        $taskId = $this->task->getId();

        $this->entityManager->remove($this->task);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(0, $this->countAttachments($this->taskColumn(), $taskId));
        self::assertNotNull($this->entityManager->find(Attachment::class, $kept->getId()));
        self::assertNotNull($this->entityManager->find(Developer::class, $this->uploader->getId()));
    }

    public function testDeletingADeveloperWhoUploadedAnAttachmentFails(): void
    {
        $uploader = $this->newDeveloper('someone@example.com', 'Someone');
        $this->persist(Attachment::forTask($this->task, $uploader, 'a.txt', 'text/plain', 1, $this->key()));

        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->entityManager->remove($uploader);
        $this->entityManager->flush();
    }

    public function testAttachmentMapping(): void
    {
        $metadata = $this->entityManager->getClassMetadata(Attachment::class);

        self::assertSame(AttachmentContext::class, $metadata->getFieldMapping('context')->enumType);
        self::assertSame(Types::BIGINT, $metadata->getTypeOfField('size'));
        self::assertSame(UtcDateTimeImmutableMicroType::NAME, $metadata->getTypeOfField('createdAt'));

        foreach (['context', 'originalName', 'mimeType', 'size', 'storageKey', 'createdAt'] as $field) {
            self::assertFalse($metadata->isNullable($field), $field);
        }

        $expected = [
            'task' => [Task::class, false, 'CASCADE'],
            'comment' => [Comment::class, true, 'RESTRICT'], // TASK 135: deleted only through CommentDeletion
            'uploadedBy' => [Developer::class, false, 'RESTRICT'],
        ];
        foreach ($expected as $association => [$target, $nullable, $onDelete]) {
            self::assertTrue($metadata->isSingleValuedAssociation($association), $association);
            self::assertSame($target, $metadata->getAssociationTargetClass($association), $association);
            $joinColumns = $metadata->getAssociationMapping($association)->joinColumns;
            self::assertCount(1, $joinColumns, $association);
            self::assertSame($nullable, $joinColumns[0]->nullable ?? true, $association);
            self::assertSame($onDelete, strtoupper((string) $joinColumns[0]->onDelete), $association);
        }
    }
}
