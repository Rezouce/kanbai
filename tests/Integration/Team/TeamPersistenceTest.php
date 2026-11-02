<?php

namespace App\Tests\Integration\Team;

use App\Entity\Developer;
use App\Entity\Team;
use App\Repository\TeamRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TeamPersistenceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function persistDeveloper(string $email, string $name): Developer
    {
        $developer = new Developer($email, $name);
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    private function persistTeam(string $name, Developer ...$members): Team
    {
        $team = new Team($name);
        foreach ($members as $member) {
            $team->addMember($member);
        }
        $this->entityManager->persist($team);
        $this->entityManager->flush();

        return $team;
    }

    private function reloadTeam(int $id): Team
    {
        $this->entityManager->clear();
        $team = $this->entityManager->find(Team::class, $id);
        self::assertNotNull($team);

        return $team;
    }

    private function teamRepository(): TeamRepository
    {
        $repository = $this->entityManager->getRepository(Team::class);
        self::assertInstanceOf(TeamRepository::class, $repository);

        return $repository;
    }

    /**
     * @param iterable<Developer> $developers
     *
     * @return list<string> sorted emails
     */
    private static function emails(iterable $developers): array
    {
        $emails = [];
        foreach ($developers as $developer) {
            $emails[] = $developer->getEmail();
        }
        sort($emails);

        return $emails;
    }

    /**
     * @param iterable<Team> $teams
     *
     * @return list<string> names, in the given order
     */
    private static function names(iterable $teams): array
    {
        $names = [];
        foreach ($teams as $team) {
            $names[] = $team->getName();
        }

        return $names;
    }

    public function testIdIsGeneratedAndNameAndStateArePersisted(): void
    {
        $team = $this->persistTeam('Backend');

        self::assertIsInt($team->getId());
        self::assertGreaterThan(0, $team->getId());

        $reloaded = $this->reloadTeam($team->getId());
        self::assertSame('Backend', $reloaded->getName());
        self::assertFalse($reloaded->isArchived());
    }

    public function testArchivedStateIsPersisted(): void
    {
        $team = $this->persistTeam('Backend');
        $id = $team->getId();

        $team->archive();
        $this->entityManager->flush();
        $reloaded = $this->reloadTeam($id);
        self::assertTrue($reloaded->isArchived());

        $reloaded->reactivate();
        $this->entityManager->flush();
        self::assertFalse($this->reloadTeam($id)->isArchived());
    }

    public function testRenameIsPersistedAndRefreshesUpdatedAt(): void
    {
        $team = $this->persistTeam('Backend');
        $id = $team->getId();
        $createdAt = $team->getCreatedAt();
        $initialUpdatedAt = $team->getUpdatedAt();

        usleep(10_000);

        $team->rename('Platform');
        $this->entityManager->flush();

        $reloaded = $this->reloadTeam($id);
        self::assertSame('Platform', $reloaded->getName());
        self::assertEquals($createdAt, $reloaded->getCreatedAt());
        self::assertGreaterThan($initialUpdatedAt, $reloaded->getUpdatedAt());
        self::assertSame('UTC', $reloaded->getUpdatedAt()->getTimezone()->getName());
    }

    public function testATeamCanHaveSeveralMembers(): void
    {
        $alice = $this->persistDeveloper('alice@example.com', 'Alice');
        $bob = $this->persistDeveloper('bob@example.com', 'Bob');
        $team = $this->persistTeam('Backend', $alice, $bob);

        $reloaded = $this->reloadTeam($team->getId());

        self::assertSame(['alice@example.com', 'bob@example.com'], self::emails($reloaded->getMembers()));
    }

    public function testADeveloperCanBelongToSeveralTeams(): void
    {
        $alice = $this->persistDeveloper('alice@example.com', 'Alice');
        $backend = $this->persistTeam('Backend', $alice);
        $frontend = $this->persistTeam('Frontend', $alice);

        self::assertSame(['alice@example.com'], self::emails($this->reloadTeam($backend->getId())->getMembers()));
        self::assertSame(['alice@example.com'], self::emails($this->reloadTeam($frontend->getId())->getMembers()));
    }

    public function testMembershipsCanBeAddedToAPersistedTeam(): void
    {
        $alice = $this->persistDeveloper('alice@example.com', 'Alice');
        $bob = $this->persistDeveloper('bob@example.com', 'Bob');
        $team = $this->persistTeam('Backend', $alice);
        $teamId = $team->getId();
        $bobId = $bob->getId();

        $reloaded = $this->reloadTeam($teamId);
        $reloaded->addMember($this->entityManager->find(Developer::class, $bobId));
        $this->entityManager->flush();

        self::assertSame(['alice@example.com', 'bob@example.com'], self::emails($this->reloadTeam($teamId)->getMembers()));
    }

    public function testAddingAnExistingMemberAgainDoesNotDuplicateTheMembership(): void
    {
        $alice = $this->persistDeveloper('alice@example.com', 'Alice');
        $team = $this->persistTeam('Backend', $alice);
        $teamId = $team->getId();
        $aliceId = $alice->getId();

        $reloaded = $this->reloadTeam($teamId);
        $reloaded->addMember($this->entityManager->find(Developer::class, $aliceId));
        $this->entityManager->flush();

        self::assertCount(1, $this->reloadTeam($teamId)->getMembers());
    }

    public function testMembershipsCanBeRemoved(): void
    {
        $alice = $this->persistDeveloper('alice@example.com', 'Alice');
        $bob = $this->persistDeveloper('bob@example.com', 'Bob');
        $team = $this->persistTeam('Backend', $alice, $bob);
        $teamId = $team->getId();
        $aliceId = $alice->getId();

        $reloaded = $this->reloadTeam($teamId);
        $reloaded->removeMember($this->entityManager->find(Developer::class, $aliceId));
        $this->entityManager->flush();

        $team = $this->reloadTeam($teamId);
        self::assertSame(['bob@example.com'], self::emails($team->getMembers()));
        // Removing a membership never deletes the developer.
        self::assertNotNull($this->entityManager->find(Developer::class, $aliceId));
    }

    public function testFindByMemberReturnsTheDeveloperTeamsOrderedByName(): void
    {
        $alice = $this->persistDeveloper('alice@example.com', 'Alice');
        $bob = $this->persistDeveloper('bob@example.com', 'Bob');
        $this->persistTeam('Platform', $alice);
        $this->persistTeam('Backend', $alice, $bob);
        $this->persistTeam('Frontend', $bob);
        $this->persistTeam('Empty');
        $aliceId = $alice->getId();
        $bobId = $bob->getId();
        $this->entityManager->clear();

        $repository = $this->teamRepository();

        self::assertSame(['Backend', 'Platform'], self::names($repository->findByMember($this->entityManager->find(Developer::class, $aliceId))));
        self::assertSame(['Backend', 'Frontend'], self::names($repository->findByMember($this->entityManager->find(Developer::class, $bobId))));
    }

    public function testFindByMemberReturnsAnEmptyListForADeveloperWithoutTeam(): void
    {
        $alice = $this->persistDeveloper('alice@example.com', 'Alice');
        $bob = $this->persistDeveloper('bob@example.com', 'Bob');
        $this->persistTeam('Backend', $bob);

        self::assertSame([], $this->teamRepository()->findByMember($alice));
    }

    public function testMembershipsAreKeptWhenTheDeveloperIsDeactivated(): void
    {
        $alice = $this->persistDeveloper('alice@example.com', 'Alice');
        $team = $this->persistTeam('Backend', $alice);
        $teamId = $team->getId();
        $aliceId = $alice->getId();

        $alice->deactivate();
        $this->entityManager->flush();

        $reloaded = $this->reloadTeam($teamId);
        self::assertSame(['alice@example.com'], self::emails($reloaded->getMembers()));

        $reloadedAlice = $this->entityManager->find(Developer::class, $aliceId);
        self::assertFalse($reloadedAlice->isActive());
        self::assertTrue($reloaded->hasMember($reloadedAlice));
        self::assertSame(['Backend'], self::names($this->teamRepository()->findByMember($reloadedAlice)));
    }

    public function testMembershipsAreKeptWhenTheTeamIsArchived(): void
    {
        $alice = $this->persistDeveloper('alice@example.com', 'Alice');
        $team = $this->persistTeam('Backend', $alice);
        $teamId = $team->getId();
        $aliceId = $alice->getId();

        $team->archive();
        $this->entityManager->flush();

        $reloaded = $this->reloadTeam($teamId);
        self::assertTrue($reloaded->isArchived());
        self::assertSame(['alice@example.com'], self::emails($reloaded->getMembers()));

        // Archived teams are still listed among the developer's teams (the caller filters if needed).
        $reloadedAlice = $this->entityManager->find(Developer::class, $aliceId);
        self::assertSame(['Backend'], self::names($this->teamRepository()->findByMember($reloadedAlice)));
    }
}
