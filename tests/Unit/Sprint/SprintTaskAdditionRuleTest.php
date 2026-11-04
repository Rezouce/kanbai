<?php

namespace App\Tests\Unit\Sprint;

use App\Domain\Sprint\SprintTaskAdditionRule;
use App\Domain\Sprint\SprintTaskAdditionViolation;
use PHPUnit\Framework\TestCase;

/**
 * TASK 051: App\Domain\Sprint\SprintTaskAdditionRule, rule of a task added to an active sprint.
 *
 * check(bool $alreadyInSprint, bool $blocked, bool $readyForWork, ?float $storyPoints,
 * bool $storyPointsRequired): ?SprintTaskAdditionViolation, null when the task may be added.
 * Checked in order: already in the sprint, blocked, not Ready for work, missing required story
 * points (the task estimate; an added task has no planned value). Story points not required by
 * the rules: a task without estimate may be added, without confirmation.
 *
 * Enum App\Domain\Sprint\SprintTaskAdditionViolation (string backed): AlreadyInSprint
 * 'already_in_sprint', Blocked 'blocked', NotReadyForWork 'not_ready_for_work',
 * MissingRequiredStoryPoints 'missing_required_story_points'.
 */
final class SprintTaskAdditionRuleTest extends TestCase
{
    public function testAReadyTaskWithStoryPointsMayBeAdded(): void
    {
        self::assertNull(SprintTaskAdditionRule::check(false, false, true, 3.0, true));
        self::assertNull(SprintTaskAdditionRule::check(false, false, true, 0.0, true));
    }

    public function testStoryPointsAreOptionalWhenTheRulesAllowIt(): void
    {
        self::assertNull(SprintTaskAdditionRule::check(false, false, true, null, false));
    }

    public function testMissingRequiredStoryPoints(): void
    {
        self::assertSame(SprintTaskAdditionViolation::MissingRequiredStoryPoints, SprintTaskAdditionRule::check(false, false, true, null, true));
    }

    public function testNotReadyForWork(): void
    {
        self::assertSame(SprintTaskAdditionViolation::NotReadyForWork, SprintTaskAdditionRule::check(false, false, false, null, true));
    }

    public function testBlockedComesBeforeNotReady(): void
    {
        self::assertSame(SprintTaskAdditionViolation::Blocked, SprintTaskAdditionRule::check(false, true, false, 3.0, false));
    }

    public function testAlreadyInSprintComesFirst(): void
    {
        self::assertSame(SprintTaskAdditionViolation::AlreadyInSprint, SprintTaskAdditionRule::check(true, true, false, null, true));
    }

    public function testViolationValues(): void
    {
        self::assertSame('already_in_sprint', SprintTaskAdditionViolation::AlreadyInSprint->value);
        self::assertSame('blocked', SprintTaskAdditionViolation::Blocked->value);
        self::assertSame('not_ready_for_work', SprintTaskAdditionViolation::NotReadyForWork->value);
        self::assertSame('missing_required_story_points', SprintTaskAdditionViolation::MissingRequiredStoryPoints->value);
    }
}
