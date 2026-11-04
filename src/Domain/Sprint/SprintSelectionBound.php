<?php

namespace App\Domain\Sprint;

use App\Domain\Sprint\Exception\InvalidSprintSelectionBoundException;

/**
 * Selection of the tasks of a sprint to start, from a bound clicked in the backlog: the tasks
 * from the top down to the bound (included), the first task not Ready for work stopping the
 * selection. Example (R ready, N not): R R R N R N, bound on the 6th → the first three.
 */
final class SprintSelectionBound
{
    /**
     * @param array<int, bool> $readyByTaskId the candidates in backlog order (top first), task id => Ready for work
     *
     * @return list<int> the selected task ids, in backlog order; empty when the first task is not ready
     *
     * @throws InvalidSprintSelectionBoundException the bound is not a candidate
     */
    public static function select(array $readyByTaskId, int $boundTaskId): array
    {
        if (!\array_key_exists($boundTaskId, $readyByTaskId)) {
            throw InvalidSprintSelectionBoundException::notInBacklog($boundTaskId);
        }

        $selected = [];
        foreach ($readyByTaskId as $taskId => $ready) {
            if (!$ready) {
                break;
            }
            $selected[] = $taskId;
            if ($taskId === $boundTaskId) {
                break;
            }
        }

        return $selected;
    }
}
