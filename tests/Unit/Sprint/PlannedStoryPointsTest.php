<?php

namespace App\Tests\Unit\Sprint;

use App\Domain\Sprint\PlannedStoryPoints;
use App\Domain\Sprint\PlannedStoryPointsViolation;
use PHPUnit\Framework\TestCase;

/**
 * TASK 046: the rule of the planned (forecast) story points of a task entering a sprint
 * (App\Domain\Sprint\PlannedStoryPoints), the single place enforcing it (preparation step and,
 * later, the sprint start).
 *
 * Contract:
 * - PlannedStoryPoints::check(?float $planned, ?float $estimated, bool $storyPointsRequired): ?PlannedStoryPointsViolation
 *   null when valid. Checked in this order:
 *   1. Negative: $planned < 0;
 *   2. Missing: $planned is null while the type/team rules require story points;
 *   3. ExceedsEstimate: $planned > $estimated (a missing estimate counts as 0).
 *   Any precision is accepted, no rounding: equal to the estimate is valid.
 * - PlannedStoryPoints::total(iterable<?float> $planned): float, the sum of the non-null values.
 * - PlannedStoryPointsViolation: string-backed enum (App\Domain\Sprint), values "negative",
 *   "missing", "exceeds_estimate".
 */
final class PlannedStoryPointsTest extends TestCase
{
    public function testTheEstimateItselfIsValid(): void
    {
        self::assertNull(PlannedStoryPoints::check(5.0, 5.0, true));
        self::assertNull(PlannedStoryPoints::check(1 / 3, 1 / 3, true));
    }

    public function testALowerValueIsValid(): void
    {
        self::assertNull(PlannedStoryPoints::check(2.5, 5.0, true));
        self::assertNull(PlannedStoryPoints::check(0.0, 5.0, true));
    }

    public function testAValueAboveTheEstimateIsRefused(): void
    {
        self::assertSame(PlannedStoryPointsViolation::ExceedsEstimate, PlannedStoryPoints::check(5.5, 5.0, true));
        self::assertSame(PlannedStoryPointsViolation::ExceedsEstimate, PlannedStoryPoints::check(5.0001, 5.0, false));
    }

    public function testANegativeValueIsRefused(): void
    {
        self::assertSame(PlannedStoryPointsViolation::Negative, PlannedStoryPoints::check(-1.0, 5.0, true));
        self::assertSame(PlannedStoryPointsViolation::Negative, PlannedStoryPoints::check(-0.5, null, false));
    }

    public function testAnEmptyValueIsValidOnlyWhenStoryPointsAreNotRequired(): void
    {
        self::assertNull(PlannedStoryPoints::check(null, 5.0, false));
        self::assertNull(PlannedStoryPoints::check(null, null, false));
        self::assertSame(PlannedStoryPointsViolation::Missing, PlannedStoryPoints::check(null, 5.0, true));
        self::assertSame(PlannedStoryPointsViolation::Missing, PlannedStoryPoints::check(null, null, true));
    }

    public function testWithoutEstimateOnlyZeroOrEmptyIsAccepted(): void
    {
        self::assertNull(PlannedStoryPoints::check(0.0, null, false));
        self::assertSame(PlannedStoryPointsViolation::ExceedsEstimate, PlannedStoryPoints::check(1.0, null, false));
    }

    public function testViolationValues(): void
    {
        self::assertSame('negative', PlannedStoryPointsViolation::Negative->value);
        self::assertSame('missing', PlannedStoryPointsViolation::Missing->value);
        self::assertSame('exceeds_estimate', PlannedStoryPointsViolation::ExceedsEstimate->value);
    }

    public function testTheTotalIsTheSumOfTheNonEmptyValues(): void
    {
        self::assertSame(0.0, PlannedStoryPoints::total([]));
        self::assertSame(0.0, PlannedStoryPoints::total([null, null]));
        self::assertEqualsWithDelta(6.5, PlannedStoryPoints::total([3.0, null, 2.5, 1.0]), 1e-9);
        self::assertEqualsWithDelta(7.5, PlannedStoryPoints::total((static function (): \Generator {
            yield 5.0;
            yield 2.5;
        })()), 1e-9);
    }
}
