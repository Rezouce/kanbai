<?php

namespace App\Entity;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Repository\TeamRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A team of developers.
 *
 * - Membership is informative only: it never restricts access to tasks or sprints.
 * - A developer can belong to several teams; the relation is owned by Team (join table `team_member`).
 * - Memberships are kept when the team is archived or when a developer is deactivated.
 */
#[ORM\Entity(repositoryClass: TeamRepository::class)]
#[ORM\Table(name: 'team')]
#[ORM\HasLifecycleCallbacks]
class Team
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: 255)]
    private string $name;

    #[ORM\Column(options: ['default' => false])]
    private bool $archived = false;

    /** @var Collection<int, Developer> */
    #[ORM\ManyToMany(targetEntity: Developer::class)]
    #[ORM\JoinTable(name: 'team_member')]
    #[ORM\JoinColumn(name: 'team_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'developer_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Collection $members;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $name)
    {
        $this->name = $name;
        $this->members = new ArrayCollection();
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

    public function isArchived(): bool
    {
        return $this->archived;
    }

    public function archive(): void
    {
        $this->archived = true;
    }

    public function reactivate(): void
    {
        $this->archived = false;
    }

    /**
     * @return Collection<int, Developer>
     */
    public function getMembers(): Collection
    {
        return $this->members;
    }

    public function hasMember(Developer $developer): bool
    {
        return $this->members->contains($developer);
    }

    /** Idempotent: adding an existing member does nothing. */
    public function addMember(Developer $developer): void
    {
        if (!$this->members->contains($developer)) {
            $this->members->add($developer);
        }
    }

    /** No-op when the developer is not a member. */
    public function removeMember(Developer $developer): void
    {
        $this->members->removeElement($developer);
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
