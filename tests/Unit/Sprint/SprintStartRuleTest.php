<?php

namespace App\Tests\Unit\Sprint;

use App\Domain\Sprint\SprintStartRule;
use App\Domain\Sprint\SprintStartViolation;
use PHPUnit\Framework\TestCase;

/**
 * TASK 049: the rule deciding whether a selected task may enter a sprint at its start
 * (App\Domain\Sprint\SprintStartRule), the single place enforcing it (start validation and the
 * start itself, TASK 050).
 *
 * Contract:
 * - A task is "without story points" when its estimate or its planned story points are null:
 *   SprintStartRule::isMissingStoryPoints(?float $estimated, ?float $planned): bool.
 * - SprintStartRule::check(bool $readyForWork, ?float $estimated, ?float $planned, bool $storyPointsRequired): ?SprintStartViolation
 *   null when the task may enter the sprint (possibly with a warning). Checked in order:
 *   1. NotReadyForWork: the task is not Ready for work;
 *   2. MissingRequiredStoryPoints: the task is without story points while the type/team rules
 *      require them (the task is excluded: no confirmation overrides it).
 * - SprintStartRule::warnsMissingStoryPoints(?float $estimated, ?float $planned, bool $storyPointsRequired): bool
 *   the task is without story points and the rules allow it: the user is warned and must confirm.
 * - SprintStartViolation: string-backed enum (App\Domain\Sprint), values "not_ready_for_work",
 *   "missing_required_story_points".
 * The planned values themselves (negative, above the estimate) stay App\Domain\Sprint\PlannedStoryPoints.
 */
final class SprintStartRuleTest extends TestCase
{
    public function testAReadyTaskWithStoryPointsMayEnter(): void
    {
        self::assertNull(SprintStartRule::check(true, 5.0, 3.0, true));
        self::assertNull(SprintStartRule::check(true, 5.0, 0.0, true));
        self::assertNull(SprintStartRule::check(true, 5.0, 5.0, false));
    }

    public function testATaskNotReadyForWorkIsRefused(): void
    {
        self::assertSame(SprintStartViolation::NotReadyForWork, SprintStartRule::check(false, 5.0, 3.0, true));
        self::assertSame(SprintStartViolation::NotReadyForWork, SprintStartRule::check(false, 5.0, 3.0, false));
        // Checked first.
        self::assertSame(SprintStartViolation::NotReadyForWork, SprintStartRule::check(false, null, null, true));
    }

    public function testMissingStoryPointsAreRefusedWhenRequired(): void
    {
        self::assertSame(SprintStartViolation::MissingRequiredStoryPoints, SprintStartRule::check(true, 5.0, null, true));
        self::assertSame(SprintStartViolation::MissingRequiredStoryPoints, SprintStartRule::check(true, null, null, true));
        // No estimate: a planned 0 does not make the task estimated.
        self::assertSame(SprintStartViolation::MissingRequiredStoryPoints, SprintStartRule::check(true, null, 0.0, true));
    }

    public function testMissingStoryPointsAreAllowedWhenNotRequired(): void
    {
        self::assertNull(SprintStartRule::check(true, 5.0, null, false));
        self::assertNull(SprintStartRule::check(true, null, null, false));
        self::assertNull(SprintStartRule::check(true, null, 0.0, false));
    }

    public function testMissingStoryPoints(): void
    {
        self::assertFalse(SprintStartRule::isMissingStoryPoints(5.0, 3.0));
        self::assertFalse(SprintStartRule::isMissingStoryPoints(5.0, 0.0));
        self::assertFalse(SprintStartRule::isMissingStoryPoints(0.0, 0.0));
        self::assertTrue(SprintStartRule::isMissingStoryPoints(5.0, null));
        self::assertTrue(SprintStartRule::isMissingStoryPoints(null, 0.0));
        self::assertTrue(SprintStartRule::isMissingStoryPoints(null, null));
    }

    public function testOnlyAllowedMissingStoryPointsWarn(): void
    {
        self::assertTrue(SprintStartRule::warnsMissingStoryPoints(5.0, null, false));
        self::assertTrue(SprintStartRule::warnsMissingStoryPoints(null, null, false));
        self::assertFalse(SprintStartRule::warnsMissingStoryPoints(5.0, 3.0, false));
        // Required: refused, not a warning.
        self::assertFalse(SprintStartRule::warnsMissingStoryPoints(5.0, null, true));
        self::assertFalse(SprintStartRule::warnsMissingStoryPoints(null, null, true));
    }

    public function testViolationValues(): void
    {
        self::assertSame('not_ready_for_work', SprintStartViolation::NotReadyForWork->value);
        self::assertSame('missing_required_story_points', SprintStartViolation::MissingRequiredStoryPoints->value);
    }
}
