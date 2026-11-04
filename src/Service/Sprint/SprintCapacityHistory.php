<?php

namespace App\Service\Sprint;

use App\Entity\Sprint;
use App\Entity\Team;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\SprintRepository;

/**
 * Capacity history of a team (read only): the last closed sprints with the done story points of
 * the tasks planned at start (the capacity) and, separately, those of the tasks added during the
 * sprint ("Not planned", never part of the capacity).
 */
final readonly class SprintCapacityHistory
{
    public const int SPRINT_COUNT = 4;

    public function __construct(
        private SprintRepository $sprints,
        private SprintOccurrenceRepository $occurrences,
    ) {
    }

    public function forTeam(Team $team): SprintCapacityHistoryResult
    {
        $sprints = $this->sprints->findLastClosedForTeam($team, self::SPRINT_COUNT);
        $sums = $this->occurrences->sumDoneStoryPointsBySprint($sprints);

        return new SprintCapacityHistoryResult(array_map(
            static fn (Sprint $sprint): SprintCapacityEntry => new SprintCapacityEntry(
                $sprint,
                $sums[(int) $sprint->getId()]['planned'],
                $sums[(int) $sprint->getId()]['notPlanned'],
            ),
            $sprints,
        ));
    }
}
