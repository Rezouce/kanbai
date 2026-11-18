<?php

namespace App\Domain\Sprint;

/**
 * Capacity warning rule: the planned story points of a new sprint compared to the historical
 * capacity (mean done story points of the last closed sprints, App\Service\Sprint\SprintCapacityHistory).
 */
final class CapacityDeviation
{
    public const float THRESHOLD = 0.1;

    /** Tolerance of the comparison, as App\Domain\Task\StoryPoints::equals() (TASK 178). */
    private const float TOLERANCE = 1e-9;

    /** abs(planned - average) / average; null without average or with a zero average. */
    public static function relative(float $planned, ?float $average): ?float
    {
        if (null === $average || 0.0 === $average) {
            return null;
        }

        return abs($planned - $average) / $average;
    }

    /** The threshold in percent (10), for display. */
    public static function thresholdPercent(): int
    {
        return (int) round(self::THRESHOLD * 100);
    }

    /** The relative deviation in percent, rounded (12.5 -> 13); null without deviation. */
    public static function percent(?float $deviation): ?int
    {
        return null === $deviation ? null : (int) round($deviation * 100);
    }

    /**
     * The deviation is strictly above THRESHOLD, up to a tolerance of 1e-9: a deviation of exactly
     * 10 % (8.8 against 8, whose float computation gives 0.10000000000000009) is no warning.
     */
    public static function isWarning(float $planned, ?float $average): bool
    {
        $deviation = self::relative($planned, $average);

        return null !== $deviation && $deviation > self::THRESHOLD + self::TOLERANCE;
    }
}
