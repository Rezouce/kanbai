<?php

namespace App\Domain\Sprint;

/**
 * Rule of the planned (forecast) story points of a task entering a sprint: never negative,
 * required when the (team, type) rules require story points, never above the estimated story
 * points of the task (a missing estimate counts as 0). Any precision is accepted, no rounding.
 */
final class PlannedStoryPoints
{
    private function __construct()
    {
    }

    /**
     * @return PlannedStoryPointsViolation|null null when valid; checked in order: negative,
     *                                          missing, exceeds the estimate
     */
    public static function check(?float $planned, ?float $estimated, bool $storyPointsRequired): ?PlannedStoryPointsViolation
    {
        if (null !== $planned && $planned < 0) {
            return PlannedStoryPointsViolation::Negative;
        }

        if (null === $planned) {
            return $storyPointsRequired ? PlannedStoryPointsViolation::Missing : null;
        }

        if ($planned > ($estimated ?? 0.0)) {
            return PlannedStoryPointsViolation::ExceedsEstimate;
        }

        return null;
    }

    /**
     * Sum of the non-empty planned values.
     *
     * @param iterable<float|null> $planned
     */
    public static function total(iterable $planned): float
    {
        $total = 0.0;
        foreach ($planned as $value) {
            $total += $value ?? 0.0;
        }

        return $total;
    }
}
