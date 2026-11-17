<?php

namespace App\Domain\Sprint\Exception;

/**
 * Thrown when the validations at the real start of a sprint (TASK 049) do not allow it: a task
 * not Ready for work, an invalid planned value, the missing story points warning not confirmed, or
 * every task excluded (TASK 163: tasks missing required story points are excluded, not refused).
 */
final class SprintStartRefusedException extends \DomainException
{
    public const string CODE = 'sprint_start_refused';

    /**
     * @param list<int> $refusedTaskIds
     */
    public static function create(array $refusedTaskIds, bool $invalidPlannedValues, bool $unconfirmedWarning, bool $allExcluded = false): self
    {
        $reasons = [];
        if ([] !== $refusedTaskIds) {
            $reasons[] = \sprintf('tasks %s cannot enter the sprint', implode(', ', $refusedTaskIds));
        }
        if ($allExcluded) {
            $reasons[] = 'every selected task is excluded (story points required)';
        }
        if ($invalidPlannedValues) {
            $reasons[] = 'some planned story points are invalid';
        }
        if ($unconfirmedWarning) {
            $reasons[] = 'the tasks without story points must be confirmed';
        }

        return new self(\sprintf('The sprint cannot start: %s.', implode('; ', $reasons)));
    }

    public static function capacityWarningNotConfirmed(): self
    {
        return new self('The sprint cannot start: the planned story points deviate from the team capacity and the warning must be confirmed (confirmCapacityWarning).');
    }
}
