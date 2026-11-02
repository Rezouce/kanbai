<?php

namespace App\Entity;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Repository\CommentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A comment on a task.
 *
 * - The content is rich text stored as a TipTap/ProseMirror JSON document
 *   (see docs/architecture.md, "Rich text format" and "Attachments"): images and
 *   files are referenced by attachment id, never embedded.
 * - Task, author and creation date are immutable; editing the content refreshes updatedAt.
 * - Deleting the task deletes its comments (ON DELETE CASCADE); the author cannot be
 *   deleted while they have comments (ON DELETE RESTRICT, developers are deactivated).
 * - Deleting a comment must go through App\Service\Comment\CommentDeletion, which also
 *   deletes the attachment files.
 */
#[ORM\Entity(repositoryClass: CommentRepository::class)]
#[ORM\Table(name: 'comment')]
#[ORM\Index(name: 'idx_comment_task_created_at', columns: ['task_id', 'created_at'])]
#[ORM\HasLifecycleCallbacks]
class Comment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Task::class)]
    #[ORM\JoinColumn(name: 'task_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Task $task;

    #[ORM\ManyToOne(targetEntity: Developer::class)]
    #[ORM\JoinColumn(name: 'author_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Developer $author;

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $content;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $updatedAt;

    /**
     * @param array<string, mixed> $content TipTap/ProseMirror JSON document
     */
    public function __construct(Task $task, Developer $author, array $content)
    {
        $this->task = $task;
        $this->author = $author;
        $this->content = $content;
        $this->createdAt = self::now();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTask(): Task
    {
        return $this->task;
    }

    public function getAuthor(): Developer
    {
        return $this->author;
    }

    /**
     * @return array<string, mixed> TipTap/ProseMirror JSON document
     */
    public function getContent(): array
    {
        return $this->content;
    }

    /**
     * @param array<string, mixed> $content TipTap/ProseMirror JSON document
     */
    public function editContent(array $content): void
    {
        $this->content = $content;
        $this->touch();
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    #[ORM\PreUpdate]
    public function touch(): void
    {
        $now = self::now();
        // Keep updatedAt strictly increasing, even within the same microsecond.
        $this->updatedAt = $now > $this->updatedAt ? $now : $this->updatedAt->modify('+1 microsecond');
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
