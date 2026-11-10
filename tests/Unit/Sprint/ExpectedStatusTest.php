<?php

namespace App\Tests\Unit\Sprint;

use App\Domain\Sprint\ExpectedStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract (TASK 058, completed by TASK 141):
 * ExpectedStatus::forPlanned(?float $plannedStoryPoints, ?float $initialTotalStoryPoints) is the
 * expected status of a task planned at sprint start.
 * - Planned story points known and initial total known: InProgress when planned < total, Done
 *   otherwise (unchanged).
 * - No planned story points (TASK 141, default rule pending product validation):
 *   - no estimated total either (task without story points, allowed by the type/team rule):
 *     InProgress;
 *   - estimated total known (forecast left empty at start): Done.
 * - Planned story points known but no estimated total (only 0 is accepted at start): Done
 *   (unchanged, outside the TASK 141 rule).
 * Never Blocked, never NotPlanned for a planned task.
 */
final class ExpectedStatusTest extends TestCase
{
    /**
     * @return iterable<string, array{?float, ?float, ExpectedStatus}>
     */
    public static function plannedCases(): iterable
    {
        // With forecast, with total (non-regression of TASK 058).
        yield 'forecast below total' => [3.0, 5.0, ExpectedStatus::InProgress];
        yield 'forecast below total, decimals' => [0.5, 1.0, ExpectedStatus::InProgress];
        yield 'zero forecast on a positive total' => [0.0, 2.0, ExpectedStatus::InProgress];
        yield 'forecast equal to total' => [5.0, 5.0, ExpectedStatus::Done];
        yield 'zero forecast on a zero total' => [0.0, 0.0, ExpectedStatus::Done];

        // Without forecast, without total: TASK 141, no longer Done.
        yield 'no forecast, no estimated total' => [null, null, ExpectedStatus::InProgress];

        // Without forecast, with total: Done.
        yield 'no forecast, positive total' => [null, 5.0, ExpectedStatus::Done];
        yield 'no forecast, zero total' => [null, 0.0, ExpectedStatus::Done];

        // With forecast, without total (only 0 passes the start validation): Done.
        yield 'zero forecast, no estimated total' => [0.0, null, ExpectedStatus::Done];
    }

    #[DataProvider('plannedCases')]
    public function testForPlanned(?float $planned, ?float $initialTotal, ExpectedStatus $expected): void
    {
        self::assertSame($expected, ExpectedStatus::forPlanned($planned, $initialTotal));
    }

    public function testATaskWithoutAnyStoryPointsIsExpectedInProgress(): void
    {
        self::assertSame(ExpectedStatus::InProgress, ExpectedStatus::forPlanned(null, null));
        self::assertNotSame(ExpectedStatus::Done, ExpectedStatus::forPlanned(null, null));
    }

    public function testAMissingForecastOnAnEstimatedTaskIsExpectedDone(): void
    {
        self::assertSame(ExpectedStatus::Done, ExpectedStatus::forPlanned(null, 8.0));
    }

    public function testForPlannedNeverReturnsNotPlanned(): void
    {
        foreach (self::plannedCases() as [$planned, $initialTotal]) {
            self::assertNotSame(ExpectedStatus::NotPlanned, ExpectedStatus::forPlanned($planned, $initialTotal));
        }
    }
}
