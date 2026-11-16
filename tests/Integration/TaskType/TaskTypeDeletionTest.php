<?php

namespace App\Tests\Integration\TaskType;

use App\Domain\ConfirmationRequiredException;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\TaskType\TaskTypeDeletion;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TaskTypeDeletionTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private TaskTypeDeletion $deletion;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->deletion = self::getContainer()->get(TaskTypeDeletion::class);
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

    private function reloadType(int $id): TaskType
    {
        $this->entityManager->clear();
        $type = $this->entityManager->find(TaskType::class, $id);
        self::assertNotNull($type);

        return $type;
    }

    public function testAnUnassociatedTypeIsSoftDeleted(): void
    {
        $type = $this->persistType('Security review');
        $id = $type->getId();

        $this->deletion->delete($type);

        // The service persists the deletion itself (no flush by the caller).
        $reloaded = $this->reloadType($id);
        self::assertTrue($reloaded->isDeleted());
        self::assertNotNull($reloaded->getDeletedAt());
        self::assertSame('Security review', $reloaded->getName());
    }

    public function testAPreloadedTypeCanBeDeletedWhenUnassociated(): void
    {
        $bugfix = $this->entityManager->getRepository(TaskType::class)->findOneBy(['name' => 'Bugfix']);
        self::assertInstanceOf(TaskType::class, $bugfix);
        $id = $bugfix->getId();

        $this->deletion->delete($bugfix);

        self::assertTrue($this->reloadType($id)->isDeleted());
    }

    /**
     * TASK 169: a type used by no task is dissociated implicitly, from every team (archived
     * ones included), in the same transaction as its deletion.
     */
    public function testATypeAssociatedWithTeamsButUsedByNoTaskIsDissociatedAndDeleted(): void
    {
        $type = $this->persistType('Security review');
        $other = $this->persistType('Security audit');
        $backend = $this->persistTeam('Backend');
        $archived = $this->persistTeam('Legacy');
        $archived->archive();
        $this->entityManager->flush();
        $this->associate($backend, $type);
        $this->associate($archived, $type);
        $this->associate($backend, $other);
        $id = $type->getId();

        $this->deletion->delete($type);

        self::assertTrue($this->reloadType($id)->isDeleted());
        $connection = $this->entityManager->getConnection();
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM team_task_type WHERE task_type_id = ?', [$id]));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM team_task_type WHERE task_type_id = ?', [$other->getId()]));
    }

    public function testAnUnconfirmedDeletionKeepsTheAssociations(): void
    {
        $type = $this->persistType('Security review');
        $this->associate($this->persistTeam('Backend'), $type);
        $id = $type->getId();

        try {
            $this->deletion->delete($type, false);
            self::fail('An unconfirmed deletion must be refused.');
        } catch (ConfirmationRequiredException) {
        }

        self::assertFalse($this->reloadType($id)->isDeleted());
        self::assertSame(1, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM team_task_type WHERE task_type_id = ?', [$id]));
    }
    public function testATypeCanBeDeletedOnceDissociatedFromAllTeams(): void
    {
        $type = $this->persistType('Security review');
        $backendAssociation = $this->associate($this->persistTeam('Backend'), $type);
        $frontendAssociation = $this->associate($this->persistTeam('Frontend'), $type);
        $id = $type->getId();

        $this->entityManager->remove($backendAssociation);
        $this->entityManager->remove($frontendAssociation);
        $this->entityManager->flush();

        $this->deletion->delete($type);

        self::assertTrue($this->reloadType($id)->isDeleted());
    }
}
