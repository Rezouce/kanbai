<?php

namespace App\Tests\Unit\Sprint;

use App\Domain\Sprint\SprintClosingRule;
use App\Domain\Sprint\SprintClosingViolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TASK 053: a modification of the story points at the sprint closing requires a comment.
 *
 * - SprintClosingRule::storyPointsModified(?float $initialTotal, ?float $doneStoryPoints, ?float $remainingStoryPoints): bool
 *   true when the revised total (revisedTotal(): done + remaining, an empty remaining counting 0)
 *   differs from the initial total of the occurrence (an empty initial total counts 0, like the
 *   missing estimate of TASK 046). An empty done value (no revised total) is never a modification:
 *   the entry is refused anyway (done_story_points_required).
 * - SprintClosingRule::commentRequired(?float $initialTotal, ?float $done, ?float $remaining, ?string $comment): bool
 *   true when the story points are modified and the comment is empty (null, or blank once trimmed).
 * - New violation SprintClosingViolation::CommentRequired, value "comment_required" (reported by
 *   the closing validation after the violations of check()).
 */
final class SprintClosingStoryPointsChangeTest extends TestCase
{
    /**
     * @return iterable<string, array{?float, ?float, ?float, bool}>
     */
    public static function changes(): iterable
    {
        yield 'same total, not done' => [5.0, 2.0, 3.0, false];
        yield 'same total, done' => [3.0, 3.0, 0.0, false];
        yield 'same total, done with empty remaining' => [3.0, 3.0, null, false];
        yield 'total increased' => [5.0, 4.0, 3.0, true];
        yield 'total decreased' => [5.0, 1.0, 1.0, true];
        yield 'done above the initial total' => [2.0, 4.0, 0.0, true];
        yield 'fractional difference' => [1.5, 1.0, 1.0, true];
        yield 'no initial total, zero revised total' => [null, 0.0, null, false];
        yield 'no initial total, revised total' => [null, 1.0, 2.0, true];
        yield 'zero initial total, zero revised total' => [0.0, 0.0, 0.0, false];
        yield 'done empty' => [5.0, null, 3.0, false];
        yield 'everything empty' => [null, null, null, false];
    }

    #[DataProvider('changes')]
    public function testStoryPointsModified(?float $initial, ?float $done, ?float $remaining, bool $expected): void
    {
        self::assertSame($expected, SprintClosingRule::storyPointsModified($initial, $done, $remaining));
    }

    /**
     * @return iterable<string, array{?float, ?float, ?float, ?string, bool}>
     */
    public static function comments(): iterable
    {
        yield 'modified, no comment' => [5.0, 1.0, 1.0, null, true];
        yield 'modified, empty comment' => [5.0, 1.0, 1.0, '', true];
        yield 'modified, blank comment' => [5.0, 1.0, 1.0, "  \n\t ", true];
        yield 'modified, commented' => [5.0, 1.0, 1.0, 'Smaller than expected', false];
        yield 'not modified, no comment' => [5.0, 2.0, 3.0, null, false];
        yield 'not modified, commented' => [5.0, 2.0, 3.0, 'On track', false];
        yield 'done empty, no comment' => [5.0, null, null, null, false];
    }

    #[DataProvider('comments')]
    public function testCommentRequired(?float $initial, ?float $done, ?float $remaining, ?string $comment, bool $expected): void
    {
        self::assertSame($expected, SprintClosingRule::commentRequired($initial, $done, $remaining, $comment));
    }

    /**
     * A task added during the sprint (no planned story points): the gap is expected, the comment
     * is never required, whatever the entered values.
     *
     * @return iterable<string, array{?float, ?float, ?float, ?string}>
     */
    public static function addedAfterStart(): iterable
    {
        yield 'no initial total, revised total' => [null, 2.0, 1.0, null];
        yield 'total increased' => [3.0, 4.0, 2.0, null];
        yield 'total decreased, blank comment' => [5.0, 1.0, 1.0, '  '];
    }

    #[DataProvider('addedAfterStart')]
    public function testCommentNotRequiredForATaskAddedDuringTheSprint(?float $initial, ?float $done, ?float $remaining, ?string $comment): void
    {
        self::assertTrue(SprintClosingRule::storyPointsModified($initial, $done, $remaining));
        self::assertFalse(SprintClosingRule::commentRequired($initial, $done, $remaining, $comment, null, true));
        self::assertTrue(SprintClosingRule::commentRequired($initial, $done, $remaining, $comment, null, false));
    }

    public function testViolationValue(): void
    {
        self::assertSame('comment_required', SprintClosingViolation::CommentRequired->value);
    }
}
