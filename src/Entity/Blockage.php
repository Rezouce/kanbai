<?php

namespace App\Entity;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * One blocking/unblocking cycle of a task. Created and closed only through Task::block() / Task::unblock().
 *
 * - A blockage is active until it is unblocked (unblockedBy/unblockedAt null); a task has at most
 *   one active blockage (partial unique index on task_id WHERE unblocked_at IS NULL).
 * - Closed blockages are kept as history; blockedAt gives the order (then id, for equal dates).
 * - The comment is mandatory; blocking data is never altered by the unblocking.
 * - Blocking is independent of the task status and of sprints.
 * - Deleting the task deletes its blockages; a developer cannot be deleted while they authored
 *   a blocking or an unblocking (developers are deactivated instead).
 */
#[ORM\Entity]
#[ORM\Table(name: 'blockage')]
// The predicate is written as PostgreSQL returns it (pg_get_expr) so that the schema comparator sees no diff.
#[ORM\UniqueConstraint(name: 'uniq_blockage_task_active', columns: ['task_id'], options: ['where' => '(unblocked_at IS NULL)'])]
class Blockage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Task::class, inversedBy: 'blockages')]
    #[ORM\JoinColumn(name: 'task_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Task $task;

    #[ORM\ManyToOne(targetEntity: Developer::class)]
    #[ORM\JoinColumn(name: 'blocked_by_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Developer $blockedBy;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank(normalizer: 'trim')]
    private string $comment;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $blockedAt;

    #[ORM\ManyToOne(targetEntity: Developer::class)]
    #[ORM\JoinColumn(name: 'unblocked_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?Developer $unblockedBy = null;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME, nullable: true)]
    private ?\DateTimeImmutable $unblockedAt = null;

    public function __construct(Task $task, Developer $blockedBy, string $comment, \DateTimeImmutable $blockedAt)
    {
        $this->task = $task;
        $this->blockedBy = $blockedBy;
        $this->comment = $comment;
        $this->blockedAt = $blockedAt->setTimezone(new \DateTimeZone('UTC'));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTask(): Task
    {
        return $this->task;
    }

    public function getBlockedBy(): Developer
    {
        return $this->blockedBy;
    }

    public function getComment(): string
    {
        return $this->comment;
    }

    public function getBlockedAt(): \DateTimeImmutable
    {
        return $this->blockedAt;
    }

    public function getUnblockedBy(): ?Developer
    {
        return $this->unblockedBy;
    }

    public function getUnblockedAt(): ?\DateTimeImmutable
    {
        return $this->unblockedAt;
    }

    public function isActive(): bool
    {
        return null === $this->unblockedAt;
    }

    /**
     * Closes the blockage. Called by Task::unblock(), which guarantees it is active.
     *
     * @internal
     */
    public function close(Developer $unblockedBy, \DateTimeImmutable $unblockedAt): void
    {
        $this->unblockedBy = $unblockedBy;
        $this->unblockedAt = $unblockedAt->setTimezone(new \DateTimeZone('UTC'));
    }
}
