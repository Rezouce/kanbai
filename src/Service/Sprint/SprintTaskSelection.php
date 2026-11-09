<?php

namespace App\Service\Sprint;

use App\Domain\Sprint\Exception\EmptySprintSelectionException;
use App\Domain\Sprint\Exception\InvalidSprintSelectionBoundException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\TeamHasActiveSprintException;
use App\Domain\Sprint\SprintSelectionBound;
use App\Entity\Task;
use App\Service\Task\Backlog;
use App\Service\Task\BacklogOptions;

/**
 * Selection of the tasks of a sprint to start (read only).
 *
 * The candidates are the whole backlog of the team, without filters, in backlog order: Done and
 * archived tasks are excluded by App\Service\Task\Backlog. The rule is
 * App\Domain\Sprint\SprintSelectionBound. Missing story points do not prevent the selection:
 * they are checked when the sprint starts (TASK 049), as is Ready for work again.
 */
final readonly class SprintTaskSelection
{
    public function __construct(
        private SprintTeamSelection $teamSelection,
        private Backlog $backlog,
    ) {
    }

    /**
     * @return list<Task> the selected tasks, in backlog order (at least one)
     *
     * @throws InvalidSprintTeamException           unknown or archived team
     * @throws TeamHasActiveSprintException         the team already has an active sprint
     * @throws InvalidSprintSelectionBoundException the bound is not in the backlog of the team, or not Ready for work
     * @throws EmptySprintSelectionException        nothing selected
     */
    public function select(int $teamId, int $boundTaskId): array
    {
        $team = $this->teamSelection->select($teamId);

        $tasks = [];
        $readyByTaskId = [];
        foreach ($this->backlog->forTeam($team, new BacklogOptions()) as $entry) {
            $tasks[$entry->task->getId()] = $entry->task;
            $readyByTaskId[$entry->task->getId()] = $entry->readyForWork;
        }

        $selected = SprintSelectionBound::select($readyByTaskId, $boundTaskId);
        if ([] === $selected) {
            throw EmptySprintSelectionException::create();
        }

        return array_map(static fn (int $taskId): Task => $tasks[$taskId], $selected);
    }
}
