<?php

namespace App\Tests\Integration\TaskType;

use App\Domain\TaskType\Exception\TaskTypeInUseException;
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

    public function testATypeAssociatedWithATeamCannotBeDeleted(): void
    {
        $type = $this->persistType('Security review');
        $this->associate($this->persistTeam('Backend'), $type);
        $id = $type->getId();

        try {
            $this->deletion->delete($type);
            self::fail('Deleting a type associated with a team must be refused.');
        } catch (TaskTypeInUseException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
        }

        $reloaded = $this->reloadType($id);
        self::assertFalse($reloaded->isDeleted());
        self::assertNull($reloaded->getDeletedAt());
    }

    public function testATypeStillAssociatedWithOneOfItsTeamsCannotBeDeleted(): void
    {
        $type = $this->persistType('Security review');
        $backendAssociation = $this->associate($this->persistTeam('Backend'), $type);
        $this->associate($this->persistTeam('Frontend'), $type);
        $id = $type->getId();

        $this->entityManager->remove($backendAssociation);
        $this->entityManager->flush();

        try {
            $this->deletion->delete($type);
            self::fail('Deleting a type still associated with a team must be refused.');
        } catch (TaskTypeInUseException) {
        }

        self::assertFalse($this->reloadType($id)->isDeleted());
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
