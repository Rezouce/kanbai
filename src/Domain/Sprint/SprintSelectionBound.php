<?php

namespace App\Domain\Sprint;

use App\Domain\Sprint\Exception\InvalidSprintSelectionBoundException;

/**
 * Selection of the tasks of a sprint to start, from a bound clicked in the backlog: the tasks
 * from the top down to the bound (included), the first task not Ready for work stopping the
 * selection. The bound itself must be Ready for work (a blocked task is not): it is the clicked
 * task, so it cannot be silently left out. Example (R ready, N not): R R R N R N, bound on the
 * 5th → the first three; bound on the 4th or the 6th → refused.
 */
final class SprintSelectionBound
{
    /**
     * @param array<int, bool> $readyByTaskId the candidates in backlog order (top first), task id => Ready for work
     *
     * @return list<int> the selected task ids, in backlog order; empty when the first task is not ready
     *
     * @throws InvalidSprintSelectionBoundException the bound is not a candidate, or not Ready for work
     */
    public static function select(array $readyByTaskId, int $boundTaskId): array
    {
        if (!\array_key_exists($boundTaskId, $readyByTaskId)) {
            throw InvalidSprintSelectionBoundException::notInBacklog($boundTaskId);
        }
        if (!$readyByTaskId[$boundTaskId]) {
            throw InvalidSprintSelectionBoundException::notReady($boundTaskId);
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
