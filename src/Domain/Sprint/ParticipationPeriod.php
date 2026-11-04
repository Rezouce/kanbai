<?php

namespace App\Domain\Sprint;

/**
 * Rule of the blockages belonging to a participation of a task in a sprint. The participation
 * runs from the occurrence addedAt to the sprint endedAt (null while the sprint is running); a
 * blockage runs from blockedAt to unblockedAt (null while still blocked). They belong together
 * when the two periods overlap, bounds included.
 */
final class ParticipationPeriod
{
    private function __construct()
    {
    }

    public static function overlapsBlockage(
        \DateTimeImmutable $start,
        ?\DateTimeImmutable $end,
        \DateTimeImmutable $blockedAt,
        ?\DateTimeImmutable $unblockedAt,
    ): bool {
        return (null === $end || $blockedAt <= $end)
            && (null === $unblockedAt || $unblockedAt >= $start);
    }
}
