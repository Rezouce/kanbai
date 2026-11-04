<?php

namespace App\Domain\Sprint;

/**
 * Rule of a task added to a sprint already active (TASK 051): it must not be in the sprint yet,
 * must not be blocked, must be Ready for work (approvals threshold of the type/team rules) and
 * must have story points when the rules require them. An added task has no planned value: only
 * its estimate counts. Story points allowed by the rules: added without confirmation.
 */
final class SprintTaskAdditionRule
{
    private function __construct()
    {
    }

    /**
     * @return SprintTaskAdditionViolation|null null when the task may be added; checked in order:
     *                                          already in the sprint, blocked, not Ready for
     *                                          work, missing required story points
     */
    public static function check(bool $alreadyInSprint, bool $blocked, bool $readyForWork, ?float $storyPoints, bool $storyPointsRequired): ?SprintTaskAdditionViolation
    {
        return match (true) {
            $alreadyInSprint => SprintTaskAdditionViolation::AlreadyInSprint,
            $blocked => SprintTaskAdditionViolation::Blocked,
            !$readyForWork => SprintTaskAdditionViolation::NotReadyForWork,
            $storyPointsRequired && null === $storyPoints => SprintTaskAdditionViolation::MissingRequiredStoryPoints,
            default => null,
        };
    }
}
