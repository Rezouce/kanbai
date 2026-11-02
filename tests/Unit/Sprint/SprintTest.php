<?php

namespace App\Tests\Unit\Sprint;

use App\Domain\Sprint\Exception\SprintAlreadyClosedException;
use App\Entity\Sprint;
use App\Entity\Team;
use PHPUnit\Framework\TestCase;

/**
 * Contract (TASK 011):
 * - new Sprint(Team $team, int $number, string $name, ?\DateTimeImmutable $startedAt = null);
 *   startedAt defaults to "now" and is always stored in UTC.
 * - The name is given at construction and never changes (no setter); the team is fixed too.
 * - A sprint is active until it is closed: close(?\DateTimeImmutable $endedAt = null) sets endedAt
 *   once (default "now", stored in UTC); closing again throws SprintAlreadyClosedException.
 */
final class SprintTest extends TestCase
{
    private Team $team;

    protected function setUp(): void
    {
        $this->team = new Team('Backend');
    }

    public function testNewSprintBelongsToItsTeamAndIsActive(): void
    {
        $startedAt = new \DateTimeImmutable('2026-03-02 09:15:30.123456', new \DateTimeZone('UTC'));
        $sprint = new Sprint($this->team, 3, 'Sprint 3 - Backend', $startedAt);

        self::assertNull($sprint->getId());
        self::assertSame($this->team, $sprint->getTeam());
        self::assertSame(3, $sprint->getNumber());
        self::assertSame('Sprint 3 - Backend', $sprint->getName());
        self::assertEquals($startedAt, $sprint->getStartedAt());
        self::assertNull($sprint->getEndedAt());
        self::assertTrue($sprint->isActive());
    }

    public function testStartedAtDefaultsToNowInUtc(): void
    {
        $before = new \DateTimeImmutable();
        $sprint = new Sprint($this->team, 1, 'Sprint 1 - Backend');
        $after = new \DateTimeImmutable();

        self::assertSame('UTC', $sprint->getStartedAt()->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $sprint->getStartedAt());
        self::assertLessThanOrEqual($after, $sprint->getStartedAt());
    }

    public function testStartedAtIsConvertedToUtcWithoutChangingTheInstant(): void
    {
        $startedAt = new \DateTimeImmutable('2026-03-02 10:15:30.123456', new \DateTimeZone('Europe/Paris'));
        $sprint = new Sprint($this->team, 1, 'Sprint 1 - Backend', $startedAt);

        self::assertSame('UTC', $sprint->getStartedAt()->getTimezone()->getName());
        self::assertSame('2026-03-02 09:15:30.123456', $sprint->getStartedAt()->format('Y-m-d H:i:s.u'));
    }

    public function testTheNameAndTheTeamCannotBeChanged(): void
    {
        self::assertTrue(class_exists(Sprint::class));
        foreach (['setName', 'rename', 'setTeam', 'setNumber'] as $method) {
            self::assertFalse(method_exists(Sprint::class, $method), sprintf('Sprint must not expose %s().', $method));
        }
    }

    public function testCloseEndsTheSprintAtTheGivenDateInUtc(): void
    {
        $sprint = new Sprint($this->team, 1, 'Sprint 1 - Backend', new \DateTimeImmutable('2026-03-02 09:00:00', new \DateTimeZone('UTC')));

        $sprint->close(new \DateTimeImmutable('2026-03-16 18:30:00.654321', new \DateTimeZone('Europe/Paris')));

        self::assertFalse($sprint->isActive());
        self::assertNotNull($sprint->getEndedAt());
        self::assertSame('UTC', $sprint->getEndedAt()->getTimezone()->getName());
        self::assertSame('2026-03-16 17:30:00.654321', $sprint->getEndedAt()->format('Y-m-d H:i:s.u'));
    }

    public function testCloseDefaultsToNowInUtc(): void
    {
        $sprint = new Sprint($this->team, 1, 'Sprint 1 - Backend', new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')));

        $before = new \DateTimeImmutable();
        $sprint->close();
        $after = new \DateTimeImmutable();

        self::assertFalse($sprint->isActive());
        self::assertNotNull($sprint->getEndedAt());
        self::assertSame('UTC', $sprint->getEndedAt()->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $sprint->getEndedAt());
        self::assertLessThanOrEqual($after, $sprint->getEndedAt());
    }

    public function testClosingTwiceIsRefusedAndKeepsTheFirstEndDate(): void
    {
        $sprint = new Sprint($this->team, 1, 'Sprint 1 - Backend', new \DateTimeImmutable('2026-03-02 09:00:00', new \DateTimeZone('UTC')));
        $sprint->close(new \DateTimeImmutable('2026-03-16 17:00:00', new \DateTimeZone('UTC')));
        $endedAt = $sprint->getEndedAt();

        try {
            $sprint->close(new \DateTimeImmutable('2026-03-20 17:00:00', new \DateTimeZone('UTC')));
            self::fail('Closing an already closed sprint must be refused.');
        } catch (SprintAlreadyClosedException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
        }

        self::assertFalse($sprint->isActive());
        self::assertSame($endedAt, $sprint->getEndedAt());
    }
}
