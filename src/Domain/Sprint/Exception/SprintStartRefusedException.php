<?php

namespace App\Domain\Sprint\Exception;

/**
 * Thrown when the validations at the real start of a sprint (TASK 049) do not allow it: a task
 * refused (not Ready for work, missing required story points), an invalid planned value, or the
 * missing story points warning not confirmed.
 */
final class SprintStartRefusedException extends \DomainException
{
    /**
     * @param list<int> $excludedTaskIds
     */
    public static function create(array $excludedTaskIds, bool $invalidPlannedValues, bool $unconfirmedWarning): self
    {
        $reasons = [];
        if ([] !== $excludedTaskIds) {
            $reasons[] = \sprintf('tasks %s cannot enter the sprint', implode(', ', $excludedTaskIds));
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
