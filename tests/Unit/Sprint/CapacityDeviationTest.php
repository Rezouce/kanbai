<?php

namespace App\Tests\Unit\Sprint;

use App\Domain\Sprint\CapacityDeviation;
use PHPUnit\Framework\TestCase;

/**
 * TASK 048: the capacity warning rule (App\Domain\Sprint\CapacityDeviation), the single place
 * comparing the planned story points of a new sprint to the historical capacity (mean done story
 * points of the last closed sprints, TASK 047).
 *
 * Contract:
 * - CapacityDeviation::THRESHOLD = 0.1 (10 %).
 * - CapacityDeviation::relative(float $planned, ?float $average): ?float
 *   abs($planned - $average) / $average; null when $average is null (no closed sprint) or 0.
 * - CapacityDeviation::isWarning(float $planned, ?float $average): bool
 *   true only when relative() is strictly greater than THRESHOLD (never when it is null).
 */
final class CapacityDeviationTest extends TestCase
{
    public function testTheRelativeDeviationFollowsTheFormula(): void
    {
        self::assertEqualsWithDelta(0.5, CapacityDeviation::relative(15.0, 10.0), 1e-12);
        self::assertEqualsWithDelta(0.5, CapacityDeviation::relative(5.0, 10.0), 1e-12);
        self::assertEqualsWithDelta(0.0, CapacityDeviation::relative(10.0, 10.0), 1e-12);
        self::assertEqualsWithDelta(1.0, CapacityDeviation::relative(0.0, 4.0), 1e-12);
        self::assertEqualsWithDelta(0.25, CapacityDeviation::relative(4.84375, 3.875), 1e-12);
    }

    public function testANullOrZeroAverageHasNoDeviation(): void
    {
        self::assertNull(CapacityDeviation::relative(12.0, null));
        self::assertNull(CapacityDeviation::relative(12.0, 0.0));
        self::assertNull(CapacityDeviation::relative(0.0, 0.0));
    }

    public function testTheWarningRequiresADeviationStrictlyAboveTenPercent(): void
    {
        self::assertSame(0.1, CapacityDeviation::THRESHOLD);
        self::assertFalse(CapacityDeviation::isWarning(11.0, 10.0));
        self::assertFalse(CapacityDeviation::isWarning(9.0, 10.0));
        self::assertFalse(CapacityDeviation::isWarning(10.5, 10.0));
        self::assertTrue(CapacityDeviation::isWarning(11.01, 10.0));
        self::assertTrue(CapacityDeviation::isWarning(8.99, 10.0));
        self::assertTrue(CapacityDeviation::isWarning(0.0, 10.0));
    }

    /**
     * TASK 192: the comparison tolerates the float error (StoryPoints::equals(), TASK 178):
     * 8.8 - 8 = 0.8000000000000007 and 0.8000000000000007 / 8 > 0.1 in floats.
     */
    public function testADeviationOfExactlyTenPercentWithAFloatErrorDoesNotWarn(): void
    {
        self::assertFalse(CapacityDeviation::isWarning(8.8, 8.0));
        self::assertFalse(CapacityDeviation::isWarning(7.2, 8.0));
        self::assertFalse(CapacityDeviation::isWarning(1.1, 1.0));
        self::assertFalse(CapacityDeviation::isWarning(0.9, 1.0));
        self::assertTrue(CapacityDeviation::isWarning(8.81, 8.0));
        self::assertTrue(CapacityDeviation::isWarning(7.19, 8.0));
        self::assertTrue(CapacityDeviation::isWarning(1.11, 1.0));
    }

    public function testANullOrZeroAverageNeverWarns(): void
    {
        self::assertFalse(CapacityDeviation::isWarning(50.0, null));
        self::assertFalse(CapacityDeviation::isWarning(50.0, 0.0));
    }
}
