<?php

namespace App\Tests\Unit\Sprint;

use App\Domain\Sprint\ParticipationPeriod;
use PHPUnit\Framework\TestCase;

/**
 * TASK 056: which blockages belong to a participation of a task in a sprint
 * (App\Domain\Sprint\ParticipationPeriod, pure rule).
 *
 * Contract:
 * - ParticipationPeriod::overlapsBlockage(\DateTimeImmutable $start, ?\DateTimeImmutable $end,
 *   \DateTimeImmutable $blockedAt, ?\DateTimeImmutable $unblockedAt): bool
 *   The participation runs from $start (the occurrence addedAt) to $end (the sprint endedAt, null
 *   while the sprint is active = still running). A blockage runs from $blockedAt to $unblockedAt
 *   (null = still blocked). True when the two periods overlap, bounds included:
 *   $blockedAt <= $end (always when $end is null) and ($unblockedAt is null or $unblockedAt >= $start).
 */
final class ParticipationPeriodTest extends TestCase
{
    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-10-01 '.$time, new \DateTimeZone('UTC'));
    }

    public function testABlockageInsideTheParticipationOverlaps(): void
    {
        self::assertTrue(ParticipationPeriod::overlapsBlockage(self::at('08:00'), self::at('18:00'), self::at('10:00'), self::at('11:00')));
    }

    public function testABlockageEntirelyBeforeOrAfterDoesNotOverlap(): void
    {
        self::assertFalse(ParticipationPeriod::overlapsBlockage(self::at('08:00'), self::at('18:00'), self::at('06:00'), self::at('07:00')));
        self::assertFalse(ParticipationPeriod::overlapsBlockage(self::at('08:00'), self::at('18:00'), self::at('19:00'), self::at('20:00')));
        self::assertFalse(ParticipationPeriod::overlapsBlockage(self::at('08:00'), self::at('18:00'), self::at('19:00'), null));
    }

    public function testABlockageStraddlingABoundOverlaps(): void
    {
        self::assertTrue(ParticipationPeriod::overlapsBlockage(self::at('08:00'), self::at('18:00'), self::at('06:00'), self::at('09:00')));
        self::assertTrue(ParticipationPeriod::overlapsBlockage(self::at('08:00'), self::at('18:00'), self::at('17:00'), self::at('20:00')));
        self::assertTrue(ParticipationPeriod::overlapsBlockage(self::at('08:00'), self::at('18:00'), self::at('06:00'), self::at('20:00')));
    }

    public function testAStillActiveBlockageStartedBeforeTheEndOverlaps(): void
    {
        self::assertTrue(ParticipationPeriod::overlapsBlockage(self::at('08:00'), self::at('18:00'), self::at('06:00'), null));
        self::assertTrue(ParticipationPeriod::overlapsBlockage(self::at('08:00'), self::at('18:00'), self::at('12:00'), null));
    }

    public function testARunningParticipationHasNoEnd(): void
    {
        self::assertTrue(ParticipationPeriod::overlapsBlockage(self::at('08:00'), null, self::at('23:00'), null));
        self::assertTrue(ParticipationPeriod::overlapsBlockage(self::at('08:00'), null, self::at('23:00'), self::at('23:30')));
        self::assertFalse(ParticipationPeriod::overlapsBlockage(self::at('08:00'), null, self::at('06:00'), self::at('07:00')));
    }

    public function testBoundsAreIncluded(): void
    {
        self::assertTrue(ParticipationPeriod::overlapsBlockage(self::at('08:00'), self::at('18:00'), self::at('06:00'), self::at('08:00')));
        self::assertTrue(ParticipationPeriod::overlapsBlockage(self::at('08:00'), self::at('18:00'), self::at('18:00'), null));
    }

    public function testTimeZonesAreCompared(): void
    {
        $paris = new \DateTimeImmutable('2026-10-01 07:30', new \DateTimeZone('Europe/Paris')); // 05:30 UTC
        self::assertFalse(ParticipationPeriod::overlapsBlockage(self::at('08:00'), self::at('18:00'), self::at('05:00'), $paris));
    }
}
