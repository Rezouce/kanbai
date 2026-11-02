<?php

namespace App\Entity;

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
}
