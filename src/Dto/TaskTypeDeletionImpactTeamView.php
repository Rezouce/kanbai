<?php

namespace App\Dto;

use App\Domain\TaskType\TaskTypeDeletionImpactTeam;

/**
 * JSON of a team of the deletion impact: {"id", "name", "archived", "associated", "taskCount"}.
 */
final readonly class TaskTypeDeletionImpactTeamView
{
    public function __construct(
        public int $id,
        public string $name,
        public bool $archived,
        public bool $associated,
        public int $taskCount,
    ) {
    }

    public static function fromImpactTeam(TaskTypeDeletionImpactTeam $entry): self
    {
        return new self(
            (int) $entry->team->getId(),
            $entry->team->getName(),
            $entry->team->isArchived(),
            $entry->associated,
            $entry->taskCount,
        );
    }
}
