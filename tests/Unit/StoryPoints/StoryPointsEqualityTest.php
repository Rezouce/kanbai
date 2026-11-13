<?php

namespace App\Tests\Unit\StoryPoints;

use App\Domain\Task\StoryPoints;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TASK 178: story points are decimals (Kanbai.md §15), so two values obtained by arithmetic
 * (0.1 + 0.2 against 0.3) must not be compared with ===.
 *
 * Contract:
 * - App\Domain\Task\StoryPoints::equals(?float $a, ?float $b): bool (static, pure domain), the
 *   single comparison of story points: true when both are null, false when exactly one is null,
 *   otherwise true when abs($a - $b) < 1e-9.
 */
final class StoryPointsEqualityTest extends TestCase
{
    /**
     * @return iterable<string, array{?float, ?float, bool}>
     */
    public static function pairs(): iterable
    {
        yield 'identical' => [3.0, 3.0, true];
        yield '0.1 + 0.2 against 0.3' => [0.1 + 0.2, 0.3, true];
        yield '0.3 - 0.1 against 0.2' => [0.3 - 0.1, 0.2, true];
        yield 'zero and negative zero' => [0.0, -0.0, true];
        yield 'different' => [1.0, 1.5, false];
        yield 'small but real difference' => [1.0, 1.000001, false];
        yield 'both null' => [null, null, true];
        yield 'null and zero' => [null, 0.0, false];
        yield 'zero and null' => [0.0, null, false];
    }

    #[DataProvider('pairs')]
    public function testEquals(?float $a, ?float $b, bool $expected): void
    {
        self::assertSame($expected, StoryPoints::equals($a, $b));
    }
}
