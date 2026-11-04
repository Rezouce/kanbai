<?php

namespace App\Tests\Unit\Sprint;

use App\Domain\Sprint\SprintClosingRule;
use App\Domain\Sprint\SprintClosingViolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TASK 052: App\Domain\Sprint\SprintClosingRule, the values entered for a task on the sprint
 * closing page (the single place enforcing them, reused by the closing itself later).
 *
 * - check(bool $done, ?float $doneStoryPoints, ?float $remainingStoryPoints): list<SprintClosingViolation>,
 *   [] when the entry is valid. $done = the current status of the task is Done.
 * - Done story points: required for every task (DoneStoryPointsRequired), >= 0 and finite
 *   (InvalidDoneStoryPoints); 0 allowed; may exceed the initial total (not known by the rule).
 * - Remaining story points, task not Done: required (RemainingStoryPointsRequired), strictly
 *   positive and finite (RemainingStoryPointsNotPositive); may exceed the initial total.
 * - Remaining story points, task Done: empty or exactly 0, anything else is RemainingStoryPointsNotZero.
 * - Violations in this order: the done one (if any), then the remaining one (if any).
 * - revisedTotal(?float $done, ?float $remaining): done + remaining (an empty remaining counts 0),
 *   null when the done value is empty.
 * - Enum values: done_story_points_required, invalid_done_story_points,
 *   remaining_story_points_required, remaining_story_points_not_positive,
 *   remaining_story_points_not_zero.
 */
final class SprintClosingRuleTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, ?float, ?float, list<SprintClosingViolation>}>
     */
    public static function entries(): iterable
    {
        yield 'not done, valid' => [false, 2.0, 3.0, []];
        yield 'not done, zero done allowed' => [false, 0.0, 1.0, []];
        yield 'not done, done above initial allowed' => [false, 100.0, 0.5, []];
        yield 'not done, remaining above initial allowed' => [false, 1.0, 100.0, []];
        yield 'not done, done missing' => [false, null, 3.0, [SprintClosingViolation::DoneStoryPointsRequired]];
        yield 'not done, done negative' => [false, -1.0, 3.0, [SprintClosingViolation::InvalidDoneStoryPoints]];
        yield 'not done, done infinite' => [false, \INF, 3.0, [SprintClosingViolation::InvalidDoneStoryPoints]];
        yield 'not done, remaining missing' => [false, 2.0, null, [SprintClosingViolation::RemainingStoryPointsRequired]];
        yield 'not done, remaining zero' => [false, 2.0, 0.0, [SprintClosingViolation::RemainingStoryPointsNotPositive]];
        yield 'not done, remaining negative' => [false, 2.0, -0.5, [SprintClosingViolation::RemainingStoryPointsNotPositive]];
        yield 'not done, remaining NAN' => [false, 2.0, \NAN, [SprintClosingViolation::RemainingStoryPointsNotPositive]];
        yield 'not done, both missing' => [false, null, null, [SprintClosingViolation::DoneStoryPointsRequired, SprintClosingViolation::RemainingStoryPointsRequired]];
        yield 'done, remaining zero' => [true, 5.0, 0.0, []];
        yield 'done, remaining empty' => [true, 5.0, null, []];
        yield 'done, zero done allowed' => [true, 0.0, 0.0, []];
        yield 'done, remaining positive' => [true, 5.0, 1.0, [SprintClosingViolation::RemainingStoryPointsNotZero]];
        yield 'done, remaining negative' => [true, 5.0, -1.0, [SprintClosingViolation::RemainingStoryPointsNotZero]];
        yield 'done, done missing' => [true, null, 0.0, [SprintClosingViolation::DoneStoryPointsRequired]];
        yield 'done, both invalid' => [true, -2.0, 3.0, [SprintClosingViolation::InvalidDoneStoryPoints, SprintClosingViolation::RemainingStoryPointsNotZero]];
    }

    /**
     * @param list<SprintClosingViolation> $expected
     */
    #[DataProvider('entries')]
    public function testCheck(bool $done, ?float $doneStoryPoints, ?float $remainingStoryPoints, array $expected): void
    {
        self::assertSame($expected, SprintClosingRule::check($done, $doneStoryPoints, $remainingStoryPoints));
    }

    public function testRevisedTotal(): void
    {
        self::assertSame(5.5, SprintClosingRule::revisedTotal(2.0, 3.5));
        self::assertSame(4.0, SprintClosingRule::revisedTotal(4.0, null));
        self::assertSame(0.0, SprintClosingRule::revisedTotal(0.0, 0.0));
        self::assertNull(SprintClosingRule::revisedTotal(null, 3.0));
    }

    public function testViolationValues(): void
    {
        self::assertSame([
            'done_story_points_required',
            'invalid_done_story_points',
            'remaining_story_points_required',
            'remaining_story_points_not_positive',
            'remaining_story_points_not_zero',
            'comment_required',
        ], array_map(static fn (SprintClosingViolation $violation): string => $violation->value, SprintClosingViolation::cases()));
    }
}
