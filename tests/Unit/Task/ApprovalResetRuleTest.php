<?php

namespace App\Tests\Unit\Task;

use App\Domain\Task\ApprovalResetRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TASK 115: App\Domain\Task\ApprovalResetRule, the pure decision of the approval reset after an
 * edit (reused by App\Service\Task\ApprovalReset / TaskEditing, which gather the facts).
 *
 * - mustReset(bool $contentChanged, bool $wasReadyBeforeChange, bool $inActiveSprint): bool
 *   (static, final class): true iff the content (title, description, DoD, story points) actually
 *   changed AND the task was Ready for work BEFORE any change of the operation AND it is in the
 *   backlog (not in an active sprint).
 * - The type change of the same operation is deliberately NOT an input: readiness is evaluated
 *   with the type the task had before the operation, so a title + type change resets iff the task
 *   was ready with its former type (scenario A), and never resets a task that was not ready
 *   (scenario B). A type change alone (no content change) never resets.
 */
final class ApprovalResetRuleTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, bool, bool, bool}>
     */
    public static function decisions(): iterable
    {
        // [content changed, was ready before the change, in an active sprint, expected reset]
        yield 'content changed, ready before, backlog (scenario A)' => [true, true, false, true];
        yield 'content changed, not ready before, backlog (scenario B)' => [true, false, false, false];
        yield 'content changed, ready before, active sprint' => [true, true, true, false];
        yield 'content changed, not ready before, active sprint' => [true, false, true, false];
        yield 'no content change (type only), ready before, backlog' => [false, true, false, false];
        yield 'no content change (type only), not ready before, backlog' => [false, false, false, false];
        yield 'no content change, ready before, active sprint' => [false, true, true, false];
        yield 'no content change, not ready before, active sprint' => [false, false, true, false];
    }

    #[DataProvider('decisions')]
    public function testTheResetDecision(bool $contentChanged, bool $wasReadyBeforeChange, bool $inActiveSprint, bool $expected): void
    {
        self::assertSame($expected, ApprovalResetRule::mustReset(
            contentChanged: $contentChanged,
            wasReadyBeforeChange: $wasReadyBeforeChange,
            inActiveSprint: $inActiveSprint,
        ));
    }
}
