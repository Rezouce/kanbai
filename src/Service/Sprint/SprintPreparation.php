<?php

namespace App\Service\Sprint;

use App\Domain\Sprint\Exception\EmptySprintSelectionException;
use App\Domain\Sprint\Exception\InvalidSprintSelectionBoundException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\TeamHasActiveSprintException;
use App\Domain\Sprint\PlannedStoryPoints;
use App\Repository\TeamTaskTypeRepository;

/**
 * Preparation step of a sprint to start (read only): the selected tasks (SprintTaskSelection)
 * with their planned story points, prefilled with the estimate unless already entered, checked
 * by App\Domain\Sprint\PlannedStoryPoints against the "story points required" rule of the
 * (team, type) association (required when there is no association), and the capacity warning of
 * the planned total (SprintCapacityCheck). Nothing is written.
 */
final readonly class SprintPreparation
{
    public function __construct(
        private SprintTaskSelection $selection,
        private TeamTaskTypeRepository $teamTaskTypes,
        private SprintCapacityCheck $capacity,
    ) {
    }

    /**
     * @param array<int, float|null> $plannedByTaskId values already entered (task id => planned
     *                                                story points, null = empty); entries of tasks
     *                                                not selected are ignored
     * @param bool                   $confirmCapacityWarning the user confirmed the capacity warning (SprintCapacityCheck)
     *
     * @throws InvalidSprintTeamException           unknown or archived team
     * @throws TeamHasActiveSprintException         the team already has an active sprint
     * @throws InvalidSprintSelectionBoundException the bound is not in the backlog of the team
     * @throws EmptySprintSelectionException        nothing selected
     */
    public function prepare(int $teamId, int $boundTaskId, array $plannedByTaskId, bool $confirmCapacityWarning = false): SprintPreparationResult
    {
        $tasks = $this->selection->select($teamId, $boundTaskId);

        // One query: the selection is non-empty and all its tasks belong to the same team.
        $requiredByTypeId = [];
        foreach ($this->teamTaskTypes->findForTeams([$tasks[0]->getTeam()]) as $association) {
            $requiredByTypeId[$association->getTaskType()->getId()] = $association->areStoryPointsRequired();
        }

        $items = [];
        foreach ($tasks as $task) {
            $estimated = $task->getStoryPoints();
            $planned = \array_key_exists($task->getId(), $plannedByTaskId) ? $plannedByTaskId[$task->getId()] : $estimated;
            $required = $requiredByTypeId[$task->getType()->getId()] ?? true;

            $items[] = new SprintPreparationItem(
                $task,
                $estimated,
                $planned,
                $required,
                PlannedStoryPoints::check($planned, $estimated, $required),
            );
        }

        $total = PlannedStoryPoints::total(array_map(static fn (SprintPreparationItem $item): ?float => $item->plannedStoryPoints, $items));

        return new SprintPreparationResult(
            $items,
            $total,
            $this->capacity->check($tasks[0]->getTeam(), $total, $confirmCapacityWarning),
        );
    }
}
