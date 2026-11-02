<?php

namespace App\Tests\Integration\Sprint;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Entity\Sprint;
use App\Entity\Team;
use App\Repository\SprintRepository;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Contract (TASK 011):
 * - Sprint is persisted with its team (ManyToOne, not null, ON DELETE RESTRICT), number, name,
 *   startedAt and nullable endedAt (UtcDateTimeImmutableMicroType).
 * - (team, number) is unique; at most one active sprint (endedAt null) per team, enforced by a partial
 *   unique index on team_id WHERE ended_at IS NULL.
 * - SprintRepository::findActiveForTeam(Team): ?Sprint.
 */
final class SprintPersistenceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Team $team;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $this->team = $this->persistTeam('Backend');
    }

    private function persistTeam(string $name): Team
    {
        $team = new Team($name);
        $this->entityManager->persist($team);
        $this->entityManager->flush();

        return $team;
    }

    private function persistSprint(Team $team, int $number, string $startedAt, ?string $endedAt = null): Sprint
    {
        $sprint = new Sprint($team, $number, sprintf('Sprint %d - %s', $number, $team->getName()), new \DateTimeImmutable($startedAt, new \DateTimeZone('UTC')));
        if (null !== $endedAt) {
            $sprint->close(new \DateTimeImmutable($endedAt, new \DateTimeZone('UTC')));
        }
        $this->entityManager->persist($sprint);
        $this->entityManager->flush();

        return $sprint;
    }

    private function repository(): SprintRepository
    {
        $repository = $this->entityManager->getRepository(Sprint::class);
        self::assertInstanceOf(SprintRepository::class, $repository);

        return $repository;
    }

    public function testSprintIsPersistedWithItsTeamAndDates(): void
    {
        $startedAt = new \DateTimeImmutable('2026-03-02 10:15:30.123456', new \DateTimeZone('Europe/Paris'));
        $sprint = new Sprint($this->team, 3, 'Sprint 3 - Backend', $startedAt);
        $this->entityManager->persist($sprint);
        $this->entityManager->flush();
        $id = $sprint->getId();

        self::assertIsInt($id);

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Sprint::class, $id);

        self::assertNotNull($reloaded);
        self::assertSame($this->team->getId(), $reloaded->getTeam()->getId());
        self::assertSame(3, $reloaded->getNumber());
        self::assertSame('Sprint 3 - Backend', $reloaded->getName());
        self::assertSame('UTC', $reloaded->getStartedAt()->getTimezone()->getName());
        self::assertSame('2026-03-02 09:15:30.123456', $reloaded->getStartedAt()->format('Y-m-d H:i:s.u'));
        self::assertNull($reloaded->getEndedAt());
        self::assertTrue($reloaded->isActive());
    }

    public function testClosingAReloadedSprintIsPersisted(): void
    {
        $sprint = $this->persistSprint($this->team, 1, '2026-03-02 09:00:00');
        $id = $sprint->getId();

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Sprint::class, $id);
        self::assertNotNull($reloaded);
        $reloaded->close(new \DateTimeImmutable('2026-03-16 17:30:00.654321', new \DateTimeZone('UTC')));
        $this->entityManager->flush();

        $this->entityManager->clear();
        $again = $this->entityManager->find(Sprint::class, $id);

        self::assertNotNull($again);
        self::assertFalse($again->isActive());
        self::assertSame('2026-03-16 17:30:00.654321', $again->getEndedAt()?->format('Y-m-d H:i:s.u'));
        self::assertSame('UTC', $again->getEndedAt()?->getTimezone()->getName());
    }

    public function testFindActiveForTeamReturnsTheActiveSprintOnly(): void
    {
        $other = $this->persistTeam('Frontend');
        $this->persistSprint($this->team, 1, '2026-01-05 09:00:00', '2026-01-19 17:00:00');
        $this->persistSprint($this->team, 2, '2026-01-19 18:00:00', '2026-02-02 17:00:00');
        $active = $this->persistSprint($this->team, 3, '2026-02-02 18:00:00');
        $otherActive = $this->persistSprint($other, 1, '2026-02-03 09:00:00');
        $this->entityManager->clear();

        $found = $this->repository()->findActiveForTeam($this->entityManager->find(Team::class, $this->team->getId()));
        self::assertNotNull($found);
        self::assertSame($active->getId(), $found->getId());

        $foundForOther = $this->repository()->findActiveForTeam($this->entityManager->find(Team::class, $other->getId()));
        self::assertNotNull($foundForOther);
        self::assertSame($otherActive->getId(), $foundForOther->getId());
    }

    public function testFindActiveForTeamReturnsNullWhenAllSprintsAreClosedOrNone(): void
    {
        $this->persistSprint($this->team, 1, '2026-01-05 09:00:00', '2026-01-19 17:00:00');
        $empty = $this->persistTeam('Frontend');

        self::assertNull($this->repository()->findActiveForTeam($this->team));
        self::assertNull($this->repository()->findActiveForTeam($empty));
    }

    public function testAtMostOneActiveSprintPerTeamAtDatabaseLevel(): void
    {
        $this->persistSprint($this->team, 1, '2026-03-02 09:00:00');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->persistSprint($this->team, 2, '2026-03-03 09:00:00');
    }

    public function testSeveralClosedSprintsOneActiveAndOtherTeamsActiveSprintsAreAllowed(): void
    {
        $other = $this->persistTeam('Frontend');
        $this->persistSprint($this->team, 1, '2026-01-05 09:00:00', '2026-01-19 17:00:00');
        $this->persistSprint($this->team, 2, '2026-01-19 18:00:00', '2026-02-02 17:00:00');
        $this->persistSprint($this->team, 3, '2026-02-02 18:00:00');
        $this->persistSprint($other, 1, '2026-02-02 18:00:00');

        $metadata = $this->entityManager->getClassMetadata(Sprint::class);
        $count = (int) $this->entityManager->getConnection()->fetchOne(
            sprintf('SELECT COUNT(*) FROM %s WHERE %s IN (?, ?)', $metadata->getTableName(), $metadata->getSingleAssociationJoinColumnName('team')),
            [$this->team->getId(), $other->getId()],
        );

        self::assertSame(4, $count);
    }

    public function testSprintNumberIsUniquePerTeam(): void
    {
        $this->persistSprint($this->team, 1, '2026-01-05 09:00:00', '2026-01-19 17:00:00');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->persistSprint($this->team, 1, '2026-01-19 18:00:00', '2026-02-02 17:00:00');
    }

    public function testTheSameSprintNumberIsAllowedInAnotherTeam(): void
    {
        $other = $this->persistTeam('Frontend');
        $first = $this->persistSprint($this->team, 1, '2026-01-05 09:00:00');
        $second = $this->persistSprint($other, 1, '2026-01-05 09:00:00');

        self::assertNotSame($first->getId(), $second->getId());
        self::assertSame(1, $second->getNumber());
    }

    public function testDeletingATeamWithSprintsFails(): void
    {
        $this->persistSprint($this->team, 1, '2026-03-02 09:00:00');

        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->entityManager->getConnection()->delete(
            $this->entityManager->getClassMetadata(Team::class)->getTableName(),
            ['id' => $this->team->getId()],
        );
    }

    public function testSprintMapping(): void
    {
        $metadata = $this->entityManager->getClassMetadata(Sprint::class);

        self::assertSame(UtcDateTimeImmutableMicroType::NAME, $metadata->getTypeOfField('startedAt'));
        self::assertFalse($metadata->isNullable('startedAt'));
        self::assertSame(UtcDateTimeImmutableMicroType::NAME, $metadata->getTypeOfField('endedAt'));
        self::assertTrue($metadata->isNullable('endedAt'));
        self::assertFalse($metadata->isNullable('name'));
        self::assertFalse($metadata->isNullable('number'));

        self::assertTrue($metadata->isSingleValuedAssociation('team'));
        self::assertSame(Team::class, $metadata->getAssociationTargetClass('team'));
        $joinColumns = $metadata->getAssociationMapping('team')->joinColumns;
        self::assertCount(1, $joinColumns);
        self::assertFalse($joinColumns[0]->nullable ?? true);
    }
}
