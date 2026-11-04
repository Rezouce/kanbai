<?php

namespace App\Domain\Sprint;

/**
 * Capacity warning rule: the planned story points of a new sprint compared to the historical
 * capacity (mean done story points of the last closed sprints, App\Service\Sprint\SprintCapacityHistory).
 */
final class CapacityDeviation
{
    public const float THRESHOLD = 0.1;

    /** abs(planned - average) / average; null without average or with a zero average. */
    public static function relative(float $planned, ?float $average): ?float
    {
        if (null === $average || 0.0 === $average) {
            return null;
        }

        return abs($planned - $average) / $average;
    }

    /** The deviation is strictly above THRESHOLD. */
    public static function isWarning(float $planned, ?float $average): bool
    {
        $deviation = self::relative($planned, $average);

        return null !== $deviation && $deviation > self::THRESHOLD;
    }
}
