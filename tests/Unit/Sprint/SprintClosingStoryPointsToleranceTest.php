<?php

namespace App\Tests\Unit\Sprint;

use App\Domain\Sprint\SprintClosingRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TASK 178: SprintClosingRule::storyPointsModified() compares story points with
 * StoryPoints::equals() (tolerance), not with ===, both for the revised total against the initial
 * total and, at an unchanged total, for done against planned and remaining against
 * max(0, initial total - planned) (TASK 123).
 *
 * Decision (Kanbai.md §15): a task without initial story points (empty initial total, counting 0)
 * whose values are entered at the closing with a non-zero revised total IS a modification, so a
 * comment is required. A zero revised total is not a modification.
 */
final class SprintClosingStoryPointsToleranceTest extends TestCase
{
    /**
     * @return iterable<string, array{?float, ?float, ?float, ?float, bool}>
     */
    public static function changes(): iterable
    {
        yield '0.1 done + 0.2 remaining for 0.3' => [0.3, 0.1, 0.2, null, false];
        yield '0.2 done + 0.1 remaining for 0.3' => [0.3, 0.2, 0.1, null, false];
        yield '0.1 done + 0.2 remaining for 0.3, 0.1 planned' => [0.3, 0.1, 0.2, 0.1, false];
        yield '0.6 done + 0.1 remaining for 0.7, 0.6 planned' => [0.7, 0.6, 0.1, 0.6, false];
        yield 'real fractional change still detected' => [0.3, 0.1, 0.25, null, true];
        yield 'move between done and remaining still detected' => [0.3, 0.2, 0.1, 0.1, true];
        yield 'no initial total, values entered' => [null, 1.0, 2.0, null, true];
        yield 'no initial total, done only' => [null, 0.5, null, null, true];
        yield 'no initial total, zero revised total' => [null, 0.0, null, null, false];
    }

    #[DataProvider('changes')]
    public function testStoryPointsModified(?float $initial, ?float $done, ?float $remaining, ?float $planned, bool $expected): void
    {
        self::assertSame($expected, SprintClosingRule::storyPointsModified($initial, $done, $remaining, $planned));
    }

    public function testNoCommentRequiredForAFloatingPointArtefact(): void
    {
        self::assertFalse(SprintClosingRule::commentRequired(0.3, 0.1, 0.2, null));
        self::assertFalse(SprintClosingRule::commentRequired(0.3, 0.1, 0.2, null, 0.1));
    }

    public function testCommentRequiredForATaskWithoutInitialStoryPoints(): void
    {
        self::assertTrue(SprintClosingRule::commentRequired(null, 1.0, 2.0, null));
        self::assertTrue(SprintClosingRule::commentRequired(null, 1.0, 2.0, '  '));
        self::assertFalse(SprintClosingRule::commentRequired(null, 1.0, 2.0, 'Not estimated before the sprint'));
    }
}
