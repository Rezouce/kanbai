<?php

namespace App\Tests\Integration\TaskUnblocking;

use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Domain\Task\UnblockAssignment;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Task\TaskUnblocking;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 120: the unblocking use case refuses a deactivated actor itself, not only the firewall
 * (MCP, commands, a session not yet invalidated).
 *
 * Contract: App\Service\Task\TaskUnblocking::unblock() throws
 * App\Domain\Developer\Exception\InactiveDeveloperException when the actor is deactivated,
 * whether he is assigned or not and whatever the assignment choice; nothing changes (the
 * blockage stays open, the assignees are untouched). An active developer still replaces a
 * deactivated sole assignee (TASK 042).
 */
final class DeactivatedActorUnblockingTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private Project $project;
    private Team $team;
    private TaskType $type;
    private Developer $creator;
    private Developer $bob;
    private Developer $carol;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);

        $this->project = new Project('Kanbai');
        $this->team = new Team('Core');
        $this->type = new TaskType('Task 120 test type');
        $association = new TeamTaskType($this->team, $this->type);
        foreach ([$this->project, $this->team, $this->type, $association] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $this->creator = $this->newDeveloper('creator@example.com', 'Creator');
        $this->bob = $this->newDeveloper('bob@example.com', 'Bob');
        $this->carol = $this->newDeveloper('carol@example.com', 'Carol');
    }

    public function testADeactivatedAssigneeCannotUnblockAndNothingChanges(): void
    {
        $id = $this->blockedTaskId(assignees: [$this->carol]);
        $this->deactivate($this->carol);

        try {
            $this->unblocking()->unblock($this->reload($id), $this->developer($this->carol));
            self::fail('A deactivated assignee must not unblock the task.');
        } catch (InactiveDeveloperException) {
        }

        $this->assertStillBlockedWithAssignees($id, [$this->carol]);
    }

    public function testADeactivatedAssigneeCannotUnblockEvenWithAChoice(): void
    {
        $id = $this->blockedTaskId(assignees: [$this->carol]);
        $this->deactivate($this->carol);

        $this->expectException(InactiveDeveloperException::class);

        $this->unblocking()->unblock($this->reload($id), $this->developer($this->carol), UnblockAssignment::AssignSelf);
    }

    public function testADeactivatedNonAssigneeCannotUnblockByReplacingTheFirstAssignee(): void
    {
        $id = $this->blockedTaskId(assignees: [$this->bob]);
        $this->deactivate($this->carol);

        try {
            $this->unblocking()->unblock($this->reload($id), $this->developer($this->carol), UnblockAssignment::ReplaceFirst);
            self::fail('A deactivated developer must not unblock the task.');
        } catch (InactiveDeveloperException) {
        }

        $this->assertStillBlockedWithAssignees($id, [$this->bob]);
    }

    public function testAnActiveDeveloperStillReplacesTheDeactivatedSoleAssignee(): void
    {
        $id = $this->blockedTaskId(assignees: [$this->carol]);
        $this->deactivate($this->carol);

        $this->unblocking()->unblock($this->reload($id), $this->developer($this->bob), UnblockAssignment::ReplaceFirst);

        $task = $this->reload($id);
        self::assertFalse($task->isBlocked());
        self::assertSame([$this->bob->getId()], array_map(static fn (Developer $d): ?int => $d->getId(), $task->getAssignees()));
    }

    // ---------------------------------------------------------------------- helpers

    /**
     * @param list<Developer> $expected
     */
    private function assertStillBlockedWithAssignees(int $id, array $expected): void
    {
        $task = $this->reload($id);
        self::assertTrue($task->isBlocked());
        self::assertSame(
            array_map(static fn (Developer $d): ?int => $d->getId(), $expected),
            array_map(static fn (Developer $d): ?int => $d->getId(), $task->getAssignees()),
        );
        self::assertNull($this->connection->fetchOne('SELECT unblocked_at FROM blockage WHERE task_id = ?', [$id]));
    }

    /**
     * @param list<Developer> $assignees
     */
    private function blockedTaskId(array $assignees): int
    {
        $task = new Task('Wait for the vendor', $this->project, $this->team, $this->type, $this->creator);
        $this->entityManager->persist($task);
        $this->entityManager->flush();
        foreach ($assignees as $assignee) {
            $task->assign($this->developer($assignee));
        }
        $task->block($this->developer($this->creator), 'Waiting for the vendor');
        $this->entityManager->flush();

        return (int) $task->getId();
    }

    private function newDeveloper(string $email, string $name): Developer
    {
        $developer = new Developer($email, $name);
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    private function deactivate(Developer $developer): void
    {
        $this->developer($developer)->deactivate();
        $this->entityManager->flush();
    }

    private function developer(Developer $developer): Developer
    {
        $managed = $this->entityManager->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function reload(int $id): Task
    {
        $this->entityManager->clear();
        $task = $this->entityManager->find(Task::class, $id);
        self::assertNotNull($task);

        return $task;
    }

    private function unblocking(): TaskUnblocking
    {
        return self::getContainer()->get(TaskUnblocking::class);
    }
}
