<?php

namespace App\Tests\Unit\Team;

use App\Entity\Developer;
use App\Entity\Team;
use Doctrine\Common\Collections\Collection;
use PHPUnit\Framework\TestCase;

final class TeamTest extends TestCase
{
    public function testConstructorSetsName(): void
    {
        $team = new Team('Backend');

        self::assertNull($team->getId());
        self::assertSame('Backend', $team->getName());
    }

    public function testNewTeamIsActiveAndHasNoMember(): void
    {
        $team = new Team('Backend');

        self::assertFalse($team->isArchived());
        self::assertInstanceOf(Collection::class, $team->getMembers());
        self::assertCount(0, $team->getMembers());
    }

    public function testRenameChangesTheName(): void
    {
        $team = new Team('Backend');

        $team->rename('Platform');

        self::assertSame('Platform', $team->getName());
    }

    public function testArchiveAndReactivate(): void
    {
        $team = new Team('Backend');

        $team->archive();
        self::assertTrue($team->isArchived());

        $team->reactivate();
        self::assertFalse($team->isArchived());
    }

    public function testTimestampsAreSetInUtcAtCreation(): void
    {
        $before = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $team = new Team('Backend');
        $after = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        self::assertSame('UTC', $team->getCreatedAt()->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $team->getCreatedAt());
        self::assertLessThanOrEqual($after, $team->getCreatedAt());
        self::assertEquals($team->getCreatedAt(), $team->getUpdatedAt());
    }

    public function testAddMember(): void
    {
        $team = new Team('Backend');
        $alice = new Developer('alice@example.com', 'Alice');

        $team->addMember($alice);

        self::assertTrue($team->hasMember($alice));
        self::assertCount(1, $team->getMembers());
        self::assertTrue($team->getMembers()->contains($alice));
    }

    public function testAddingTheSameMemberTwiceIsIdempotent(): void
    {
        $team = new Team('Backend');
        $alice = new Developer('alice@example.com', 'Alice');

        $team->addMember($alice);
        $team->addMember($alice);

        self::assertCount(1, $team->getMembers());
    }

    public function testATeamCanHaveSeveralMembers(): void
    {
        $team = new Team('Backend');
        $alice = new Developer('alice@example.com', 'Alice');
        $bob = new Developer('bob@example.com', 'Bob');

        $team->addMember($alice);
        $team->addMember($bob);

        self::assertCount(2, $team->getMembers());
        self::assertTrue($team->hasMember($alice));
        self::assertTrue($team->hasMember($bob));
    }

    public function testADeveloperCanBelongToSeveralTeams(): void
    {
        $backend = new Team('Backend');
        $frontend = new Team('Frontend');
        $alice = new Developer('alice@example.com', 'Alice');

        $backend->addMember($alice);
        $frontend->addMember($alice);

        self::assertTrue($backend->hasMember($alice));
        self::assertTrue($frontend->hasMember($alice));
    }

    public function testRemoveMember(): void
    {
        $team = new Team('Backend');
        $alice = new Developer('alice@example.com', 'Alice');
        $bob = new Developer('bob@example.com', 'Bob');
        $team->addMember($alice);
        $team->addMember($bob);

        $team->removeMember($alice);

        self::assertFalse($team->hasMember($alice));
        self::assertTrue($team->hasMember($bob));
        self::assertCount(1, $team->getMembers());
    }

    public function testRemovingANonMemberIsANoOp(): void
    {
        $team = new Team('Backend');
        $alice = new Developer('alice@example.com', 'Alice');
        $bob = new Developer('bob@example.com', 'Bob');
        $team->addMember($alice);

        $team->removeMember($bob);

        self::assertCount(1, $team->getMembers());
        self::assertTrue($team->hasMember($alice));
    }

    public function testMembershipsAreKeptWhenTheTeamIsArchived(): void
    {
        $team = new Team('Backend');
        $alice = new Developer('alice@example.com', 'Alice');
        $team->addMember($alice);

        $team->archive();

        self::assertTrue($team->hasMember($alice));
    }

    public function testMembershipsAreKeptWhenTheDeveloperIsDeactivated(): void
    {
        $team = new Team('Backend');
        $alice = new Developer('alice@example.com', 'Alice');
        $team->addMember($alice);

        $alice->deactivate();

        self::assertTrue($team->hasMember($alice));
    }
}
