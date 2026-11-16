<?php

namespace App\Entity;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Repository\TaskTypeRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A global task type (Bugfix, Feature development...), shared between teams.
 *
 * - The list is extensible: the default types are seeded by a migration, others can be created.
 * - Names are unique case-insensitively among non-deleted types, enforced by
 *   TaskTypeManagement only (no database index; see docs/architecture.md, "Task types").
 * - Types are soft-deleted (deletedAt) so that tasks and sprint histories keep their original type;
 *   deletion is refused while a task uses the type; its team associations are dropped implicitly (see TaskTypeDeletion).
 * - Team availability is modelled by TeamTaskType.
 */
#[ORM\Entity(repositoryClass: TaskTypeRepository::class)]
#[ORM\Table(name: 'task_type')]
#[ORM\HasLifecycleCallbacks]
class TaskType
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: 255)]
    private string $name;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME, nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $name)
    {
        $this->name = $name;
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function rename(string $name): void
    {
        $this->name = $name;
    }

    public function isDeleted(): bool
    {
        return null !== $this->deletedAt;
    }

    public function getDeletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    /**
     * Soft delete. Use TaskTypeDeletion, which refuses a type still used by a task and drops its team associations.
     */
    public function markAsDeleted(): void
    {
        $this->deletedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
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
        $this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
