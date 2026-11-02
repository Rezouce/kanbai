<?php

namespace App\Domain\Sprint;

/**
 * Status a task is expected to reach by the end of a sprint, computed when it enters the sprint.
 *
 * - InProgress: planned story points known and lower than the task's total at sprint start.
 * - Done: every other planned case (full total planned, or story points unknown).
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
        return null !== $plannedStoryPoints && null !== $initialTotalStoryPoints && $plannedStoryPoints < $initialTotalStoryPoints
            ? self::InProgress
            : self::Done;
    }
}
