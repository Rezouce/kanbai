<?php

namespace App\Tests\Integration\TaskType;

use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\TeamTaskTypeRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TeamTaskTypePersistenceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function persistTeam(string $name): Team
    {
        $team = new Team($name);
        $this->entityManager->persist($team);
        $this->entityManager->flush();

        return $team;
    }

    private function persistType(string $name): TaskType
    {
        $type = new TaskType($name);
        $this->entityManager->persist($type);
        $this->entityManager->flush();

        return $type;
    }

    private function associate(Team $team, TaskType $type): TeamTaskType
    {
        $association = new TeamTaskType($team, $type);
        $this->entityManager->persist($association);
        $this->entityManager->flush();

        return $association;
    }

    private function team(int $id): Team
    {
        $team = $this->entityManager->find(Team::class, $id);
        self::assertNotNull($team);

        return $team;
    }

    private function type(int $id): TaskType
    {
        $type = $this->entityManager->find(TaskType::class, $id);
        self::assertNotNull($type);

        return $type;
    }

    private function repository(): TeamTaskTypeRepository
    {
        $repository = $this->entityManager->getRepository(TeamTaskType::class);
        self::assertInstanceOf(TeamTaskTypeRepository::class, $repository);

        return $repository;
    }

    /**
     * @param iterable<TaskType|Team> $items
     *
     * @return list<string> names, in the given order
     */
    private static function names(iterable $items): array
    {
        $names = [];
        foreach ($items as $item) {
            $names[] = $item->getName();
        }

        return $names;
    }

    public function testAssociationIsPersisted(): void
    {
        $team = $this->persistTeam('Backend');
        $type = $this->persistType('Security review');
        $association = $this->associate($team, $type);
        $associationId = $association->getId();
        $teamId = $team->getId();
        $typeId = $type->getId();

        self::assertIsInt($associationId);
        $this->entityManager->clear();

        $reloaded = $this->entityManager->find(TeamTaskType::class, $associationId);
        self::assertNotNull($reloaded);
        self::assertSame($teamId, $reloaded->getTeam()->getId());
        self::assertSame($typeId, $reloaded->getTaskType()->getId());
    }

    public function testATeamCanHaveSeveralTypesOrderedByName(): void
    {
        $team = $this->persistTeam('Backend');
        $review = $this->persistType('Security review');
        $audit = $this->persistType('Security audit');
        $this->associate($team, $review);
        $this->associate($team, $audit);
        $teamId = $team->getId();
        $this->entityManager->clear();

        $types = $this->repository()->findTypesForTeam($this->team($teamId));

        self::assertSame(['Security audit', 'Security review'], self::names($types));
        self::assertContainsOnlyInstancesOf(TaskType::class, $types);
    }

    public function testATypeCanBeAssociatedWithSeveralTeams(): void
    {
        $backend = $this->persistTeam('Backend');
        $frontend = $this->persistTeam('Frontend');
        $type = $this->persistType('Security review');
        $this->associate($frontend, $type);
        $this->associate($backend, $type);
        $backendId = $backend->getId();
        $frontendId = $frontend->getId();
        $typeId = $type->getId();
        $this->entityManager->clear();

        $repository = $this->repository();
        self::assertSame(['Security review'], self::names($repository->findTypesForTeam($this->team($backendId))));
        self::assertSame(['Security review'], self::names($repository->findTypesForTeam($this->team($frontendId))));
        self::assertSame(['Backend', 'Frontend'], self::names($repository->findTeamsForType($this->type($typeId))));
    }

    public function testATeamWithoutAssociationHasNoType(): void
    {
        $team = $this->persistTeam('Backend');
        $other = $this->persistTeam('Frontend');
        $this->associate($other, $this->persistType('Security review'));

        self::assertSame([], $this->repository()->findTypesForTeam($team));
    }

    public function testATypeWithoutAssociationHasNoTeam(): void
    {
        $type = $this->persistType('Security review');

        self::assertSame([], $this->repository()->findTeamsForType($type));
    }

    public function testPreloadedTypesAreNotAssociatedWithNewTeams(): void
    {
        $team = $this->persistTeam('Backend');

        self::assertSame([], $this->repository()->findTypesForTeam($team));
    }

    public function testIsAssociatedAndFindOneByTeamAndType(): void
    {
        $backend = $this->persistTeam('Backend');
        $frontend = $this->persistTeam('Frontend');
        $type = $this->persistType('Security review');
        $association = $this->associate($backend, $type);

        $repository = $this->repository();
        self::assertTrue($repository->isAssociated($backend, $type));
        self::assertFalse($repository->isAssociated($frontend, $type));
        self::assertSame($association, $repository->findOneByTeamAndType($backend, $type));
        self::assertNull($repository->findOneByTeamAndType($frontend, $type));
    }

    public function testAssociationCanBeRemovedWithoutDeletingTheTeamOrTheType(): void
    {
        $backend = $this->persistTeam('Backend');
        $frontend = $this->persistTeam('Frontend');
        $type = $this->persistType('Security review');
        $this->associate($backend, $type);
        $this->associate($frontend, $type);
        $backendId = $backend->getId();
        $frontendId = $frontend->getId();
        $typeId = $type->getId();
        $this->entityManager->clear();

        $repository = $this->repository();
        $association = $repository->findOneByTeamAndType($this->team($backendId), $this->type($typeId));
        self::assertNotNull($association);
        $this->entityManager->remove($association);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $backend = $this->team($backendId);
        $type = $this->type($typeId);
        self::assertFalse($repository->isAssociated($backend, $type));
        self::assertSame([], $repository->findTypesForTeam($backend));
        self::assertSame(['Frontend'], self::names($repository->findTeamsForType($type)));
        self::assertTrue($repository->isAssociated($this->team($frontendId), $type));
        self::assertFalse($type->isDeleted());
    }

    public function testFindTypesForTeamExcludesSoftDeletedTypes(): void
    {
        $team = $this->persistTeam('Backend');
        $kept = $this->persistType('Security review');
        $deleted = $this->persistType('Security audit');
        $this->associate($team, $kept);
        $this->associate($team, $deleted);
        $deleted->markAsDeleted();
        $this->entityManager->flush();
        $teamId = $team->getId();
        $this->entityManager->clear();

        self::assertSame(['Security review'], self::names($this->repository()->findTypesForTeam($this->team($teamId))));
    }

    public function testTheSamePairCannotBeAssociatedTwice(): void
    {
        $team = $this->persistTeam('Backend');
        $type = $this->persistType('Security review');
        $this->associate($team, $type);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->associate($team, $type);
    }
}
