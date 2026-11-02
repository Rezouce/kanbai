<?php

namespace App\Entity;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use Doctrine\ORM\Mapping as ORM;

/**
 * A developer's approval of a task. Created and removed only through Task::approve() / Task::withdrawApproval().
 *
 * - Each (task, developer) pair is unique; the task creator never approves (enforced by Task).
 * - approvedAt gives the approvers their order (then id, for equal dates).
 * - Deleting the task deletes its approvals; a developer cannot be deleted while they hold
 *   an approval (developers are deactivated instead, and keep their approvals).
 */
#[ORM\Entity]
#[ORM\Table(name: 'approval')]
#[ORM\UniqueConstraint(name: 'uniq_approval_task_developer', columns: ['task_id', 'developer_id'])]
class Approval
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Task::class, inversedBy: 'approvals')]
    #[ORM\JoinColumn(name: 'task_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Task $task;

    #[ORM\ManyToOne(targetEntity: Developer::class)]
    #[ORM\JoinColumn(name: 'developer_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Developer $developer;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $approvedAt;

    public function __construct(Task $task, Developer $developer, \DateTimeImmutable $approvedAt)
    {
        $this->task = $task;
        $this->developer = $developer;
        $this->approvedAt = $approvedAt->setTimezone(new \DateTimeZone('UTC'));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTask(): Task
    {
        return $this->task;
    }

    public function getDeveloper(): Developer
    {
        return $this->developer;
    }

    public function getApprovedAt(): \DateTimeImmutable
    {
        return $this->approvedAt;
    }
}
