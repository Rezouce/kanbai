<?php

namespace App\Entity;

use App\Domain\TaskType\Exception\InvalidRequiredApprovalsException;
use App\Repository\TeamTaskTypeRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Association between a team and a task type: the type is available to the team.
 *
 * - A first-class entity (not a plain join table) so per-association rules
 *   (required approvals, mandatory story points: TASK 007) can be added to it.
 * - Each (team, task type) pair is unique.
 * - Removing the association never deletes the team nor the type; a type cannot be
 *   deleted while an association exists (FK without cascade on task_type_id).
 */
#[ORM\Entity(repositoryClass: TeamTaskTypeRepository::class)]
#[ORM\Table(name: 'team_task_type')]
#[ORM\UniqueConstraint(name: 'uniq_team_task_type_team_type', columns: ['team_id', 'task_type_id'])]
class TeamTaskType
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Team::class)]
    #[ORM\JoinColumn(name: 'team_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Team $team;

    #[ORM\ManyToOne(targetEntity: TaskType::class)]
    #[ORM\JoinColumn(name: 'task_type_id', referencedColumnName: 'id', nullable: false)]
    private TaskType $taskType;

    #[ORM\Column(options: ['default' => 2])]
    private int $requiredApprovals = 2;

    #[ORM\Column(options: ['default' => true])]
    private bool $storyPointsRequired = true;

    public function __construct(Team $team, TaskType $taskType)
    {
        $this->team = $team;
        $this->taskType = $taskType;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTeam(): Team
    {
        return $this->team;
    }

    public function getTaskType(): TaskType
    {
        return $this->taskType;
    }

    public function getRequiredApprovals(): int
    {
        return $this->requiredApprovals;
    }

    /**
     * @throws InvalidRequiredApprovalsException when negative
     */
    public function changeRequiredApprovals(int $requiredApprovals): void
    {
        if ($requiredApprovals < 0) {
            throw InvalidRequiredApprovalsException::negative($requiredApprovals);
        }

        $this->requiredApprovals = $requiredApprovals;
    }

    public function areStoryPointsRequired(): bool
    {
        return $this->storyPointsRequired;
    }

    public function changeStoryPointsRequired(bool $storyPointsRequired): void
    {
        $this->storyPointsRequired = $storyPointsRequired;
    }
}
