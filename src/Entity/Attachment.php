<?php

namespace App\Entity;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Domain\Attachment\AttachmentContext;
use App\Repository\AttachmentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Metadata of a stored file (attachment or image) of a task.
 *
 * - Created only through the named constructors, which set a consistent
 *   context/comment pair; nothing can be moved afterwards.
 * - The bytes live outside the database, in the storage directory, under the opaque
 *   storageKey (see App\Service\Attachment\AttachmentStorage); the original name is
 *   display metadata only.
 * - Rich text documents reference attachments by id (docs/architecture.md, "Attachments").
 * - Deleting the task deletes the rows (ON DELETE CASCADE). A comment with attachments cannot be
 *   deleted directly (ON DELETE RESTRICT): CommentDeletion deletes the rows then the files. The uploader
 *   cannot be deleted (ON DELETE RESTRICT, developers are deactivated).
 */
#[ORM\Entity(repositoryClass: AttachmentRepository::class)]
#[ORM\Table(name: 'attachment')]
#[ORM\UniqueConstraint(name: 'uniq_attachment_storage_key', columns: ['storage_key'])]
class Attachment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Task::class)]
    #[ORM\JoinColumn(name: 'task_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Task $task;

    #[ORM\Column(length: 32, enumType: AttachmentContext::class)]
    private AttachmentContext $context;

    #[ORM\ManyToOne(targetEntity: Comment::class)]
    #[ORM\JoinColumn(name: 'comment_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?Comment $comment;

    #[ORM\ManyToOne(targetEntity: Developer::class)]
    #[ORM\JoinColumn(name: 'uploaded_by_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Developer $uploadedBy;

    #[ORM\Column(length: 255)]
    private string $originalName;

    #[ORM\Column(length: 255)]
    private string $mimeType;

    #[ORM\Column(type: Types::BIGINT)]
    private int $size;

    #[ORM\Column(length: 64)]
    private string $storageKey;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $createdAt;

    private function __construct(
        Task $task,
        AttachmentContext $context,
        ?Comment $comment,
        Developer $uploadedBy,
        string $originalName,
        string $mimeType,
        int $size,
        string $storageKey,
    ) {
        $this->task = $task;
        $this->context = $context;
        $this->comment = $comment;
        $this->uploadedBy = $uploadedBy;
        $this->originalName = $originalName;
        $this->mimeType = $mimeType;
        $this->size = $size;
        $this->storageKey = $storageKey;
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * File attached directly to the task.
     */
    public static function forTask(Task $task, Developer $uploadedBy, string $originalName, string $mimeType, int $size, string $storageKey): self
    {
        return new self($task, AttachmentContext::Task, null, $uploadedBy, $originalName, $mimeType, $size, $storageKey);
    }

    /**
     * Image or file referenced from the task description.
     */
    public static function forDescription(Task $task, Developer $uploadedBy, string $originalName, string $mimeType, int $size, string $storageKey): self
    {
        return new self($task, AttachmentContext::Description, null, $uploadedBy, $originalName, $mimeType, $size, $storageKey);
    }

    /**
     * Image or file referenced from the task DoD.
     */
    public static function forDod(Task $task, Developer $uploadedBy, string $originalName, string $mimeType, int $size, string $storageKey): self
    {
        return new self($task, AttachmentContext::Dod, null, $uploadedBy, $originalName, $mimeType, $size, $storageKey);
    }

    /**
     * Image or file referenced from a comment; it belongs to the task of the comment.
     */
    public static function forComment(Comment $comment, Developer $uploadedBy, string $originalName, string $mimeType, int $size, string $storageKey): self
    {
        return new self($comment->getTask(), AttachmentContext::Comment, $comment, $uploadedBy, $originalName, $mimeType, $size, $storageKey);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTask(): Task
    {
        return $this->task;
    }

    public function getContext(): AttachmentContext
    {
        return $this->context;
    }

    public function getComment(): ?Comment
    {
        return $this->comment;
    }

    public function getUploadedBy(): Developer
    {
        return $this->uploadedBy;
    }

    public function getOriginalName(): string
    {
        return $this->originalName;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    /**
     * Size in bytes.
     */
    public function getSize(): int
    {
        return $this->size;
    }

    public function getStorageKey(): string
    {
        return $this->storageKey;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
