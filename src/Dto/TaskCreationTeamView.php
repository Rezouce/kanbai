<?php

namespace App\Dto;

use App\Entity\Team;

/**
 * Team offered for a task creation: {"id", "name", "archived", "taskTypes": [TaskTypeView]}.
 */
final readonly class TaskCreationTeamView
{
    /**
     * @param list<TaskTypeView> $taskTypes
     */
    public function __construct(
        public int $id,
        public string $name,
        public bool $archived,
        public array $taskTypes,
    ) {
    }

    /**
     * @param list<TaskTypeView> $taskTypes
     */
    public static function fromTeam(Team $team, array $taskTypes): self
    {
        return new self((int) $team->getId(), $team->getName(), $team->isArchived(), $taskTypes);
    }
}
