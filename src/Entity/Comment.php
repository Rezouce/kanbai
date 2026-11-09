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
 * - A comment may also be associated with a sprint occurrence of the same task (comment of a story
 *   points modification at the sprint closing, TASK 053): at most one comment per occurrence
 *   (unique), the occurrence cannot be deleted while it has a comment (ON DELETE RESTRICT).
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

    #[ORM\OneToOne(targetEntity: SprintOccurrence::class)]
    #[ORM\JoinColumn(name: 'sprint_occurrence_id', referencedColumnName: 'id', nullable: true, unique: true, onDelete: 'RESTRICT')]
    private ?SprintOccurrence $sprintOccurrence;

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $content;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $updatedAt;

    private bool $keepUpdatedAt = false;

    /**
     * @param array<string, mixed> $content TipTap/ProseMirror JSON document
     *
     * @throws \InvalidArgumentException the occurrence is of another task
     */
    public function __construct(Task $task, Developer $author, array $content, ?SprintOccurrence $sprintOccurrence = null)
    {
        if (null !== $sprintOccurrence && $sprintOccurrence->getTask() !== $task) {
            throw new \InvalidArgumentException('The sprint occurrence is of another task.');
        }
        $this->sprintOccurrence = $sprintOccurrence;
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

    public function getSprintOccurrence(): ?SprintOccurrence
    {
        return $this->sprintOccurrence;
    }

    /**
     * A sprint closing comment (associated with an occurrence) is part of the immutable history.
     */
    public function isClosingComment(): bool
    {
        return null !== $this->sprintOccurrence;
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

    /**
     * Replaces the content without refreshing updatedAt: used when the file references of a
     * just-created comment are rewritten (the content is not edited, TASK 105).
     *
     * @param array<string, mixed> $content
     */
    public function rewriteFileReferences(array $content): void
    {
        if ($content === $this->content) {
            return;
        }
        $this->content = $content;
        $this->keepUpdatedAt = true;
    }

    #[ORM\PreUpdate]
    public function refreshOnUpdate(): void
    {
        if ($this->keepUpdatedAt) {
            $this->keepUpdatedAt = false;

            return;
        }
        $this->touch();
    }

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
