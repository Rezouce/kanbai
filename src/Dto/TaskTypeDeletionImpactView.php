<?php

namespace App\Dto;

use App\Domain\TaskType\TaskTypeDeletionImpact;

/**
 * JSON of GET /api/task-types/{id}/deletion-impact:
 * {"taskCount": int, "teams": [{"id", "name", "archived"}]} (teams: App\Dto\TeamView).
 */
final readonly class TaskTypeDeletionImpactView
{
    /**
     * @param list<TeamView> $teams
     */
    public function __construct(
        public int $taskCount,
        public array $teams,
    ) {
    }

    public static function fromImpact(TaskTypeDeletionImpact $impact): self
    {
        return new self($impact->taskCount, array_map(TeamView::fromTeam(...), $impact->teams));
    }
}
