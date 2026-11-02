<?php

namespace App\Tests\Integration\TaskType;

use App\Domain\TaskType\Exception\TaskTypeInUseException;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\TaskType\TaskTypeDeletion;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 005 DoD: a type can only be deleted once all its tasks are reassigned and all teams dissociated.
 */
final class TaskTypeDeletionWithTasksTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private TaskTypeDeletion $deletion;
    private Project $project;
    private Team $team;
    private Developer $creator;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->deletion = self::getContainer()->get(TaskTypeDeletion::class);

        $this->project = new Project('Kanbai');
        $this->team = new Team('Core');
        $this->creator = new Developer('creator-deletion@example.com', 'Creator');
        $this->creator->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($this->project);
        $this->entityManager->persist($this->team);
        $this->entityManager->persist($this->creator);
        $this->entityManager->flush();
    }

    private function persistType(string $name): TaskType
    {
        $type = new TaskType($name);
        $this->entityManager->persist($type);
        $this->entityManager->flush();

        return $type;
    }

    private function persistTask(string $title, TaskType $type): Task
    {
        $task = new Task($title, $this->project, $this->team, $type, $this->creator);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }

    private function reloadType(int $id): TaskType
    {
        $this->entityManager->clear();
        $type = $this->entityManager->find(TaskType::class, $id);
        self::assertNotNull($type);

        return $type;
    }

    private function assertDeletionRefused(TaskType $type): void
    {
        $id = $type->getId();

        try {
            $this->deletion->delete($type);
            self::fail('Deleting a type still used by a task must be refused.');
        } catch (TaskTypeInUseException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
        }

        $reloaded = $this->reloadType($id);
        self::assertFalse($reloaded->isDeleted());
        self::assertNull($reloaded->getDeletedAt());
    }

    public function testATypeUsedByATaskCannotBeDeletedEvenWithoutTeamAssociation(): void
    {
        $type = $this->persistType('Security review');
        $task = $this->persistTask('Audit login', $type);
        $taskId = $task->getId();

        $this->assertDeletionRefused($type);

        $reloadedTask = $this->entityManager->find(Task::class, $taskId);
        self::assertNotNull($reloadedTask);
        self::assertSame($type->getId(), $reloadedTask->getType()->getId());
    }

    public function testATypeUsedByATaskAndAssociatedWithATeamCannotBeDeleted(): void
    {
        $type = $this->persistType('Security review');
        $this->entityManager->persist(new TeamTaskType($this->team, $type));
        $this->persistTask('Audit login', $type);

        $this->assertDeletionRefused($type);
    }

    public function testAnArchivedTaskStillBlocksTheDeletionOfItsType(): void
    {
        $type = $this->persistType('Security review');
        $task = $this->persistTask('Audit login', $type);
        $task->archive();
        $this->entityManager->flush();
        self::assertTrue($task->isArchived());

        $this->assertDeletionRefused($type);
    }

    public function testATypeOnlyBlockedByOneOfSeveralTasksCannotBeDeleted(): void
    {
        $type = $this->persistType('Security review');
        $other = $this->persistType('Other type');
        $first = $this->persistTask('First', $type);
        $this->persistTask('Second', $type);
        $this->persistTask('Unrelated', $other);

        // Freeing only one of the two tasks is not enough.
        $this->entityManager->remove($first);
        $this->entityManager->flush();

        $this->assertDeletionRefused($type);
    }

    public function testATypeCanBeDeletedOnceItsTasksNoLongerReferenceIt(): void
    {
        // The Task contract has no type setter: removing the tasks is what frees the type here.
        $type = $this->persistType('Security review');
        $active = $this->persistTask('Active', $type);
        $archived = $this->persistTask('Archived', $type);
        $archived->archive();
        $this->entityManager->flush();
        $id = $type->getId();

        $this->entityManager->remove($active);
        $this->entityManager->remove($archived);
        $this->entityManager->flush();

        $this->deletion->delete($type);

        $reloaded = $this->reloadType($id);
        self::assertTrue($reloaded->isDeleted());
        self::assertNotNull($reloaded->getDeletedAt());
    }

    public function testATypeCanBeDeletedOnceTasksAreFreedAndTeamsDissociated(): void
    {
        $type = $this->persistType('Security review');
        $association = new TeamTaskType($this->team, $type);
        $this->entityManager->persist($association);
        $task = $this->persistTask('Audit login', $type);
        $id = $type->getId();

        // Still refused while both a task and a team reference the type.
        try {
            $this->deletion->delete($type);
            self::fail('Deleting a type used by a task and a team must be refused.');
        } catch (TaskTypeInUseException) {
        }

        // Still refused once only the team is dissociated.
        $this->entityManager->remove($association);
        $this->entityManager->flush();
        try {
            $this->deletion->delete($type);
            self::fail('Deleting a type still used by a task must be refused.');
        } catch (TaskTypeInUseException) {
        }

        $this->entityManager->remove($task);
        $this->entityManager->flush();

        $this->deletion->delete($type);

        self::assertTrue($this->reloadType($id)->isDeleted());
    }
}
