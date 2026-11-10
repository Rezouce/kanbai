<?php

namespace App\Domain\Sprint;

/**
 * Status a task is expected to reach by the end of a sprint, computed when it enters the sprint.
 *
 * - InProgress: planned story points lower than the task's total at sprint start, or neither planned
 *   story points nor total known (TASK 141, rule to be validated by product).
 * - Done: every other planned case (full total planned, or planned story points unknown with a known total,
 *   or 0 planned without total).
 * - NotPlanned: the task was added after the sprint started.
 */
enum ExpectedStatus: string
{
    case InProgress = 'in_progress';
    case Done = 'done';
    case NotPlanned = 'not_planned';

    /**
     * Expected status of a task planned at sprint start (rule of TASK 058).
     */
    public static function forPlanned(?float $plannedStoryPoints, ?float $initialTotalStoryPoints): self
    {
        if (null === $plannedStoryPoints) {
            return null === $initialTotalStoryPoints ? self::InProgress : self::Done;
        }

        return null !== $initialTotalStoryPoints && $plannedStoryPoints < $initialTotalStoryPoints
            ? self::InProgress
            : self::Done;
    }
}
