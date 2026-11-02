<?php

namespace App\Entity;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Domain\Sprint\Exception\SprintAlreadyClosedException;
use App\Repository\SprintRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A sprint of one team. Its tasks (from any project) are represented by SprintOccurrence.
 *
 * - The team, number and name are fixed at creation; the number is unique within the team.
 * - A sprint is active until it is closed (endedAt null); a team has at most one active sprint
 *   (partial unique index on team_id WHERE ended_at IS NULL). Closing happens once.
 * - A team cannot be deleted while it has sprints (foreign key ON DELETE RESTRICT).
 */
#[ORM\Entity(repositoryClass: SprintRepository::class)]
#[ORM\Table(name: 'sprint')]
#[ORM\UniqueConstraint(name: 'uniq_sprint_team_number', columns: ['team_id', 'number'])]
// The predicate is written as PostgreSQL returns it (pg_get_expr) so that the schema comparator sees no diff.
#[ORM\UniqueConstraint(name: 'uniq_sprint_team_active', columns: ['team_id'], options: ['where' => '(ended_at IS NULL)'])]
class Sprint
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Team::class)]
    #[ORM\JoinColumn(name: 'team_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Team $team;

    #[ORM\Column]
    #[Assert\Positive]
    private int $number;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: 255)]
    private string $name;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME, nullable: true)]
    private ?\DateTimeImmutable $endedAt = null;

    public function __construct(Team $team, int $number, string $name, ?\DateTimeImmutable $startedAt = null)
    {
        $this->team = $team;
        $this->number = $number;
        $this->name = $name;
        $this->startedAt = self::utc($startedAt);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTeam(): Team
    {
        return $this->team;
    }

    public function getNumber(): int
    {
        return $this->number;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getEndedAt(): ?\DateTimeImmutable
    {
        return $this->endedAt;
    }

    public function isActive(): bool
    {
        return null === $this->endedAt;
    }

    /**
     * Ends the sprint (default "now").
     *
     * @throws SprintAlreadyClosedException when the sprint is already closed
     */
    public function close(?\DateTimeImmutable $endedAt = null): void
    {
        if (!$this->isActive()) {
            throw SprintAlreadyClosedException::forSprint($this->id);
        }

        $this->endedAt = self::utc($endedAt);
    }

    private static function utc(?\DateTimeImmutable $date): \DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');

        return null === $date ? new \DateTimeImmutable('now', $utc) : $date->setTimezone($utc);
    }
}
