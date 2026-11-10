<?php

namespace App\Service\Sprint;

use App\Domain\Sprint\CapacityDeviation;
use App\Entity\Team;

/**
 * Capacity warning of a new sprint (read only): its planned story points compared by
 * App\Domain\Sprint\CapacityDeviation to the mean capacity of SprintCapacityHistory (Not planned
 * excluded). Reused by the preparation step and, later, the sprint start.
 */
final readonly class SprintCapacityCheck
{
    public function __construct(
        private SprintCapacityHistory $history,
    ) {
    }

    public function check(Team $team, float $plannedStoryPoints, bool $confirmed): SprintCapacityCheckResult
    {
        $average = $this->history->forTeam($team)->averageDoneStoryPoints();

        return new SprintCapacityCheckResult(
            $average,
            CapacityDeviation::relative($plannedStoryPoints, $average),
            CapacityDeviation::isWarning($plannedStoryPoints, $average),
            $confirmed,
            $plannedStoryPoints,
        );
    }
}
