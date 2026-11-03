<?php

namespace App\Service\Task;

use App\Entity\Team;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\TaskRepository;

/**
 * The backlog of a team: its non-archived tasks, ordered by backlogPosition ASC then id ASC
 * (the first entry is the top, the highest priority). Read only.
 *
 * A task in an active sprint stays in the backlog conceptually; it is listed only when the
 * options ask for it. Archived teams stay consultable.
 */
final class Backlog
{
    public function __construct(
        private readonly TaskRepository $tasks,
        private readonly SprintOccurrenceRepository $occurrences,
        private readonly ReadyForWork $readyForWork,
    ) {
    }

    /**
     * @return list<BacklogEntry>
     */
    public function forTeam(Team $team, BacklogOptions $options): array
    {
        $tasks = $this->tasks->findBacklogOfTeam($team, $options->includeDone);
        $inActiveSprint = $this->occurrences->findTaskIdsInActiveSprint($tasks);

        $listed = [];
        foreach ($tasks as $task) {
            $active = isset($inActiveSprint[$task->getId()]);
            if ($active && !$options->includeInActiveSprint) {
                continue;
            }
            $listed[] = [$task, $active];
        }

        $ready = $this->readyForWork->evaluateMany(array_column($listed, 0));

        $entries = [];
        foreach ($listed as [$task, $active]) {
            $entries[] = new BacklogEntry($task, $active, $ready[$task->getId()]);
        }

        return $entries;
    }
}
