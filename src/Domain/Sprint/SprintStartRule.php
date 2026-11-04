<?php

namespace App\Domain\Sprint;

/**
 * Rule of a selected task entering a sprint at its start: it must be Ready for work, and have
 * story points (estimate and planned value) when the (team, type) rules require them. A task
 * without story points allowed by the rules may enter, after a warning confirmed by the user;
 * no confirmation overrides a violation. The planned values themselves are
 * App\Domain\Sprint\PlannedStoryPoints.
 */
final class SprintStartRule
{
    private function __construct()
    {
    }

    /**
     * @return SprintStartViolation|null null when the task may enter; checked in order: not
     *                                   Ready for work, missing required story points
     */
    public static function check(bool $readyForWork, ?float $estimated, ?float $planned, bool $storyPointsRequired): ?SprintStartViolation
    {
        if (!$readyForWork) {
            return SprintStartViolation::NotReadyForWork;
        }

        if ($storyPointsRequired && self::isMissingStoryPoints($estimated, $planned)) {
            return SprintStartViolation::MissingRequiredStoryPoints;
        }

        return null;
    }

    /** The task has no estimate or no planned story points. */
    public static function isMissingStoryPoints(?float $estimated, ?float $planned): bool
    {
        return null === $estimated || null === $planned;
    }

    /** Without story points while the rules allow it: the user is warned and must confirm. */
    public static function warnsMissingStoryPoints(?float $estimated, ?float $planned, bool $storyPointsRequired): bool
    {
        return !$storyPointsRequired && self::isMissingStoryPoints($estimated, $planned);
    }
}
