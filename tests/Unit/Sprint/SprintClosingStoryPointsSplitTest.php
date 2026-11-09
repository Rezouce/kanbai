<?php

namespace App\Tests\Unit\Sprint;

use App\Domain\Sprint\SprintClosingRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TASK 123: any modification of the story points at the sprint closing requires a comment, not
 * only a modification of the total (TASK 053).
 *
 * The initial values of an occurrence are its planned story points (initial "done") and its
 * initial total; the initial "remaining" is max(0, initial total - planned), an empty initial
 * total counting 0.
 *
 * - SprintClosingRule::storyPointsModified(?float $initialTotal, ?float $done, ?float $remaining, ?float $plannedStoryPoints = null): bool
 *   true when the revised total differs from the initial total (unchanged rule) or, when the
 *   planned story points are known, when the done value differs from them or the remaining value
 *   (empty counting 0) differs from the initial remaining. Planned unknown (task added during the
 *   sprint, or planned without estimate): only the total is compared, as before. An empty done
 *   value is never a modification (the entry is refused anyway).
 * - SprintClosingRule::commentRequired(?float $initialTotal, ?float $done, ?float $remaining, ?string $comment, ?float $plannedStoryPoints = null): bool
 *   storyPointsModified() with the same values and an empty comment (null or blank).
 */
final class SprintClosingStoryPointsSplitTest extends TestCase
{
    /**
     * @return iterable<string, array{?float, ?float, ?float, ?float, bool}> initial total, planned, done, remaining, expected
     */
    public static function changes(): iterable
    {
        yield 'nothing changed, partially planned' => [5.0, 3.0, 3.0, 2.0, false];
        yield 'nothing changed, fully planned and done' => [3.0, 3.0, 3.0, 0.0, false];
        yield 'nothing changed, fully planned, empty remaining' => [3.0, 3.0, 3.0, null, false];
        yield 'done changed, same total' => [5.0, 3.0, 4.0, 1.0, true];
        yield 'done lowered, same total' => [5.0, 5.0, 1.0, 4.0, true];
        yield 'done zero, same total' => [2.0, 2.0, 0.0, 2.0, true];
        yield 'remaining changed alone' => [5.0, 3.0, 3.0, 4.0, true];
        yield 'remaining lowered alone' => [5.0, 3.0, 3.0, 1.0, true];
        yield 'total changed' => [5.0, 3.0, 4.0, 3.0, true];
        yield 'fractional move, same total' => [3.0, 1.5, 2.0, 1.0, true];
        yield 'planned without initial total, unchanged' => [null, 0.0, 0.0, 0.0, false];
        yield 'planned unknown, same total, split moved' => [5.0, null, 1.0, 4.0, false];
        yield 'planned unknown, total changed' => [5.0, null, 1.0, 1.0, true];
        yield 'done empty' => [5.0, 3.0, null, 2.0, false];
    }

    #[DataProvider('changes')]
    public function testStoryPointsModified(?float $initialTotal, ?float $planned, ?float $done, ?float $remaining, bool $expected): void
    {
        self::assertSame($expected, SprintClosingRule::storyPointsModified($initialTotal, $done, $remaining, $planned));
    }

    /**
     * @return iterable<string, array{?float, ?float, ?float, ?float, ?string, bool}> initial total, planned, done, remaining, comment, expected
     */
    public static function comments(): iterable
    {
        yield 'done changed alone, same total, no comment: refused' => [5.0, 3.0, 4.0, 1.0, null, true];
        yield 'done changed alone, same total, blank comment: refused' => [5.0, 3.0, 4.0, 1.0, " \t\n", true];
        yield 'remaining changed alone, no comment: refused' => [5.0, 3.0, 3.0, 4.0, null, true];
        yield 'nothing changed, no comment: accepted' => [5.0, 3.0, 3.0, 2.0, null, false];
        yield 'nothing changed, Done task, no comment: accepted' => [2.0, 2.0, 2.0, 0.0, null, false];
        yield 'done changed, commented: accepted' => [5.0, 3.0, 4.0, 1.0, 'Moved forward', false];
        yield 'remaining changed, commented: accepted' => [5.0, 3.0, 3.0, 4.0, 'Bigger than expected', false];
    }

    #[DataProvider('comments')]
    public function testCommentRequired(?float $initialTotal, ?float $planned, ?float $done, ?float $remaining, ?string $comment, bool $expected): void
    {
        self::assertSame($expected, SprintClosingRule::commentRequired($initialTotal, $done, $remaining, $comment, $planned));
    }
}
