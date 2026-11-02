<?php

namespace App\Tests\Integration\TaskType;

use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\TeamTaskTypeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 007: persistence of the per team/type association rules.
 */
final class TeamTaskTypeRulesPersistenceTest extends KernelTestCase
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

    private function reload(int $associationId): TeamTaskType
    {
        $association = $this->entityManager->find(TeamTaskType::class, $associationId);
        self::assertNotNull($association);

        return $association;
    }

    private function repository(): TeamTaskTypeRepository
    {
        $repository = $this->entityManager->getRepository(TeamTaskType::class);
        self::assertInstanceOf(TeamTaskTypeRepository::class, $repository);

        return $repository;
    }

    public function testANewAssociationIsPersistedWithTheDefaultRules(): void
    {
        $association = $this->associate($this->persistTeam('Backend'), $this->persistType('Security review'));
        $associationId = $association->getId();
        self::assertIsInt($associationId);
        $this->entityManager->clear();

        $reloaded = $this->reload($associationId);
        self::assertSame(2, $reloaded->getRequiredApprovals());
        self::assertTrue($reloaded->areStoryPointsRequired());
    }

    /**
     * Rows inserted without the rule columns (e.g. associations created before
     * TASK 007) get the defaults from the database itself.
     */
    public function testTheDatabaseAppliesTheDefaultRulesToARowInsertedWithoutThem(): void
    {
        $team = $this->persistTeam('Backend');
        $type = $this->persistType('Security review');
        $teamId = $team->getId();
        $typeId = $type->getId();

        $this->entityManager->getConnection()->insert('team_task_type', [
            'team_id' => $teamId,
            'task_type_id' => $typeId,
        ]);
        $this->entityManager->clear();

        $team = $this->entityManager->find(Team::class, $teamId);
        $type = $this->entityManager->find(TaskType::class, $typeId);
        self::assertNotNull($team);
        self::assertNotNull($type);
        $association = $this->repository()->findOneByTeamAndType($team, $type);
        self::assertNotNull($association);
        self::assertSame(2, $association->getRequiredApprovals());
        self::assertTrue($association->areStoryPointsRequired());
    }

    public function testModifiedRulesArePersisted(): void
    {
        $association = $this->associate($this->persistTeam('Backend'), $this->persistType('Security review'));
        $associationId = $association->getId();
        self::assertIsInt($associationId);
        $this->entityManager->clear();

        $association = $this->reload($associationId);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired(false);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $reloaded = $this->reload($associationId);
        self::assertSame(0, $reloaded->getRequiredApprovals());
        self::assertFalse($reloaded->areStoryPointsRequired());

        $reloaded->changeRequiredApprovals(5);
        $reloaded->changeStoryPointsRequired(true);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $reloaded = $this->reload($associationId);
        self::assertSame(5, $reloaded->getRequiredApprovals());
        self::assertTrue($reloaded->areStoryPointsRequired());
    }

    public function testRulesAreIndependentForEachTypeAndTeamPair(): void
    {
        $backend = $this->persistTeam('Backend');
        $frontend = $this->persistTeam('Frontend');
        $review = $this->persistType('Security review');
        $audit = $this->persistType('Security audit');
        $changedId = $this->associate($backend, $review)->getId();
        $sameTypeOtherTeamId = $this->associate($frontend, $review)->getId();
        $sameTeamOtherTypeId = $this->associate($backend, $audit)->getId();
        self::assertIsInt($changedId);
        self::assertIsInt($sameTypeOtherTeamId);
        self::assertIsInt($sameTeamOtherTypeId);
        $this->entityManager->clear();

        $changed = $this->reload($changedId);
        $changed->changeRequiredApprovals(4);
        $changed->changeStoryPointsRequired(false);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $changed = $this->reload($changedId);
        self::assertSame(4, $changed->getRequiredApprovals());
        self::assertFalse($changed->areStoryPointsRequired());

        foreach ([$sameTypeOtherTeamId, $sameTeamOtherTypeId] as $untouchedId) {
            $untouched = $this->reload($untouchedId);
            self::assertSame(2, $untouched->getRequiredApprovals());
            self::assertTrue($untouched->areStoryPointsRequired());
        }
    }
}
