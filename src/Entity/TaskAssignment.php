<?php

namespace App\Entity;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use Doctrine\ORM\Mapping as ORM;

/**
 * A developer assigned to a task. Created and removed only through Task::assign() / Task::unassign().
 *
 * - Each (task, developer) pair is unique.
 * - assignedAt gives the assignees their order (then id, for equal dates).
 * - Deleting the task deletes its assignments; a developer is never deleted by it
 *   (and cannot be deleted while assigned: developers are deactivated instead).
 */
#[ORM\Entity]
#[ORM\Table(name: 'task_assignment')]
#[ORM\UniqueConstraint(name: 'uniq_task_assignment_task_developer', columns: ['task_id', 'developer_id'])]
class TaskAssignment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Task::class, inversedBy: 'assignments')]
    #[ORM\JoinColumn(name: 'task_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Task $task;

    #[ORM\ManyToOne(targetEntity: Developer::class)]
    #[ORM\JoinColumn(name: 'developer_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Developer $developer;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $assignedAt;

    public function __construct(Task $task, Developer $developer, \DateTimeImmutable $assignedAt)
    {
        $this->task = $task;
        $this->developer = $developer;
        $this->assignedAt = $assignedAt->setTimezone(new \DateTimeZone('UTC'));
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

    public function getAssignedAt(): \DateTimeImmutable
    {
        return $this->assignedAt;
    }
}
