<?php

namespace App\Tests\Integration\Concurrency;

use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\TeamHasActiveSprintException;
use App\Domain\Task\Exception\InvalidStatusTransitionException;
use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Sprint\SprintStart;
use App\Service\Task\McpTaskStart;
use App\Service\Task\TaskStatusTransition;
use App\Tests\Functional\Concurrency\ConcurrentCommit;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 075: the services decide on the state read again under their locks, not on what their
 * caller read before (service level; the HTTP and MCP behaviour is in tests/Functional/Concurrency).
 *
 * Concurrency simulated deterministically: the caller holds entities loaded in the EntityManager,
 * then a "concurrent request" commits a change with plain SQL behind the back of the
 * EntityManager (the loaded instances are stale, as in a request that read them before the other
 * one committed); or ConcurrentCommit fires during the call (after the service's own read, or
 * right before its flush).
 *
 * - TaskStatusTransition::transition(): a task taken meanwhile (In progress, assigned) is refused
 *   (InvalidStatusTransitionException) and the given Task reflects the stored state afterwards.
 * - McpTaskStart::start(): a task archived or deleted after the service read it returns null
 *   ("Task not found."), nothing is written.
 * - SprintStart::start(): a team archived after the caller read it refuses the start
 *   (InvalidSprintTeamException); an active sprint only detected by the database (unique
 *   violation of uniq_sprint_team_active at flush) is reported as TeamHasActiveSprintException,
 *   not as a database exception.
 */
final class ConcurrentWritesTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private string $suffix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testAStatusChangeDecidesOnTheStateReadUnderTheLock(): void
    {
        $alice = $this->register('alice');
        $bob = $this->register('bob');
        [$team, $type] = $this->newTeam();
        $task = $this->persistTask($team, $type, $alice, inActiveSprint: true);
        // Bob's request read the task (To do, unassigned); Alice's start is committed meanwhile.
        $this->connection->executeStatement("UPDATE task SET status = 'in_progress' WHERE id = ?", [$task->getId()]);
        $this->connection->executeStatement('INSERT INTO task_assignment (task_id, developer_id, assigned_at) VALUES (?, ?, NOW())', [$task->getId(), $alice->getId()]);
        self::assertSame(TaskStatus::ToDo, $task->getStatus(), 'Precondition: the instance is stale.');

        try {
            $this->transition()->transition($task, TaskStatus::InProgress, $bob);
            self::fail('The transition must be refused.');
        } catch (InvalidStatusTransitionException) {
        }

        self::assertSame(TaskStatus::InProgress, $task->getStatus());
        self::assertSame([$alice->getId()], array_map(static fn (Developer $d): ?int => $d->getId(), $task->getAssignees()));
        self::assertSame([$alice->getId()], array_map('intval', $this->connection->fetchFirstColumn('SELECT developer_id FROM task_assignment WHERE task_id = ?', [$task->getId()])));
    }

    public function testMcpStartOfATaskArchivedAfterTheReadIsNotFound(): void
    {
        $alice = $this->register('alice');
        [$team, $type] = $this->newTeam();
        $taskId = (int) $this->persistTask($team, $type, $alice, inActiveSprint: true)->getId();
        $race = $this->afterTaskRead($taskId, 'UPDATE task SET archived_at = NOW() WHERE id = ?');

        $result = $this->mcpStart()->start($taskId, $this->managedDeveloper($alice));

        self::assertTrue($race->fired(), 'The concurrent change must happen during the call.');
        self::assertNull($result);
        self::assertSame('todo', $this->connection->fetchOne('SELECT status FROM task WHERE id = ?', [$taskId]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM task_assignment WHERE task_id = ?', [$taskId]));
    }

    public function testMcpStartOfATaskDeletedAfterTheReadIsNotFound(): void
    {
        $alice = $this->register('alice');
        [$team, $type] = $this->newTeam();
        $taskId = (int) $this->persistTask($team, $type, $alice)->getId();
        $race = $this->afterTaskRead($taskId, 'DELETE FROM task WHERE id = ?');

        $result = $this->mcpStart()->start($taskId, $this->managedDeveloper($alice));

        self::assertTrue($race->fired(), 'The concurrent change must happen during the call.');
        self::assertNull($result);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM task_assignment WHERE task_id = ?', [$taskId]));
    }

    public function testASprintStartOnATeamArchivedAfterTheReadIsRefused(): void
    {
        $alice = $this->register('alice');
        [$team, $type] = $this->newTeam();
        $task = $this->persistTask($team, $type, $alice);
        // The caller read the team (active); it is archived meanwhile.
        $this->connection->executeStatement('UPDATE team SET archived = true WHERE id = ?', [$team->getId()]);
        self::assertFalse($team->isArchived(), 'Precondition: the instance is stale.');

        try {
            $this->sprintStart()->start((int) $team->getId(), [(int) $task->getId() => null], true, true);
            self::fail('The start must be refused.');
        } catch (InvalidSprintTeamException) {
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM sprint WHERE team_id = ?', [$team->getId()]));
    }

    public function testAnActiveSprintDetectedByTheDatabaseIsReportedAsABusinessConflict(): void
    {
        $alice = $this->register('alice');
        [$team, $type] = $this->newTeam();
        $task = $this->persistTask($team, $type, $alice);
        $teamId = (int) $team->getId();
        $race = ConcurrentCommit::beforeInsertFlush($this->entityManager, Sprint::class, static function (Connection $connection) use ($teamId): void {
            $connection->executeStatement("INSERT INTO sprint (number, name, started_at, team_id) VALUES (99, 'Sprint 99 - concurrent', NOW(), ?)", [$teamId]);
        });

        try {
            $this->sprintStart()->start($teamId, [(int) $task->getId() => null], true, true);
            self::fail('The start must be refused.');
        } catch (TeamHasActiveSprintException) {
        }

        self::assertTrue($race->fired(), 'The concurrent change must happen during the call.');
        self::assertLessThanOrEqual(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM sprint WHERE team_id = ? AND ended_at IS NULL', [$teamId]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM sprint_occurrence WHERE task_id = ?', [$task->getId()]));
    }

    // ---------------------------------------------------------------- helpers

    private function afterTaskRead(int $taskId, string $sql): ConcurrentCommit
    {
        // The service must hydrate the task itself (and fire the listener) when it reads it.
        $this->entityManager->clear();

        return ConcurrentCommit::afterLoad($this->entityManager, Task::class, $taskId, static function (Connection $connection) use ($sql, $taskId): void {
            $connection->executeStatement($sql, [$taskId]);
        });
    }

    private function managedDeveloper(Developer $developer): Developer
    {
        $managed = $this->entityManager->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function register(string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($this->suffix.'-'.$name.'@example.com', ucfirst($name), 'S3cret-password!');
    }

    /**
     * No approval required, story points not required.
     *
     * @return array{Team, TaskType}
     */
    private function newTeam(): array
    {
        $team = new Team('Concurrency team '.$this->suffix);
        $type = new TaskType('Concurrency type '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired(false);
        foreach ([$team, $type, $association] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        return [$team, $type];
    }

    /**
     * A backlog task; with $inActiveSprint, planned in a new active sprint of the team (TASK 119:
     * only such a task changes status, so the race itself decides the outcome).
     */
    private function persistTask(Team $team, TaskType $type, Developer $creator, bool $inActiveSprint = false): Task
    {
        $project = new Project('Concurrency project '.$this->suffix);
        $task = new Task('Contended', $project, $team, $type, $creator);
        $this->entityManager->persist($project);
        $this->entityManager->persist($task);
        $this->entityManager->flush();
        if ($inActiveSprint) {
            $sprint = new Sprint($team, 1, 'Sprint '.$this->suffix);
            $this->entityManager->persist($sprint);
            $this->entityManager->flush();
            $this->entityManager->persist(SprintOccurrence::planned($sprint, $task, null));
            $this->entityManager->flush();
        }

        return $task;
    }

    private function transition(): TaskStatusTransition
    {
        return self::getContainer()->get(TaskStatusTransition::class);
    }

    private function mcpStart(): McpTaskStart
    {
        return self::getContainer()->get(McpTaskStart::class);
    }

    private function sprintStart(): SprintStart
    {
        return self::getContainer()->get(SprintStart::class);
    }
}
