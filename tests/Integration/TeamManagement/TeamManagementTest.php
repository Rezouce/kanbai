<?php

namespace App\Tests\Integration\TeamManagement;

use App\Domain\Team\Exception\TeamHasSprintsException;
use App\Domain\Team\Exception\TeamHasTasksException;
use App\Domain\Team\Exception\TeamNeverHadSprintException;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Team\TeamManagement;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 018: team management use cases (App\Service\Team\TeamManagement).
 *
 * Contract:
 * - create(string $name): Team -- persists and flushes a new active team, name trimmed.
 * - rename(Team $team, string $name): void -- flushes the trimmed name (archived teams too).
 * - delete(Team $team): void -- removes the team (with its memberships and type
 *   associations) only if it never had a sprint and has no task:
 *   * TeamHasSprintsException when it has (or had) a sprint (checked first: archive instead);
 *   * TeamHasTasksException when tasks reference it (move/delete them first).
 * - archive(Team $team): void -- logical archiving, only if the team has had at least one
 *   sprint (active or closed), else TeamNeverHadSprintException; idempotent; no cascade.
 * - reactivate(Team $team): void -- idempotent.
 * - The three exceptions live in App\Domain\Team\Exception\ and extend \DomainException.
 * - Refused operations leave the database unchanged.
 *
 * The service needs a public test alias (`test.App\Service\Team\TeamManagement`) under
 * `when@test` in config/services.yaml as long as no controller uses it.
 */
final class TeamManagementTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private TeamManagement $management;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->management = self::getContainer()->get(TeamManagement::class);
    }

    // ---------------------------------------------------------------- create / rename

    public function testCreatePersistsAnActiveTeamWithATrimmedName(): void
    {
        $team = $this->management->create('  Core  ');

        self::assertNotNull($team->getId());
        $reloaded = $this->reload($team);
        self::assertSame('Core', $reloaded->getName());
        self::assertFalse($reloaded->isArchived());
    }

    public function testRenamePersistsTheTrimmedName(): void
    {
        $team = $this->persistTeam('Core');

        $this->management->rename($team, '  Platform  ');

        self::assertSame('Platform', $this->reload($team)->getName());
    }

    public function testAnArchivedTeamCanBeRenamedAndStaysArchived(): void
    {
        $team = $this->persistTeam('Core');
        $this->persistSprint($team, closed: true);
        $team->archive();
        $this->entityManager->flush();

        $this->management->rename($team, 'Legacy core');

        $reloaded = $this->reload($team);
        self::assertSame('Legacy core', $reloaded->getName());
        self::assertTrue($reloaded->isArchived());
    }

    // ---------------------------------------------------------------- delete

    public function testATeamWithoutSprintNorTaskIsDeletedWithItsMembershipsAndTypeAssociations(): void
    {
        $team = $this->persistTeam('Core');
        $developer = $this->persistDeveloper('member@example.com');
        $type = $this->persistType();
        $team->addMember($developer);
        $this->entityManager->persist(new TeamTaskType($team, $type));
        $this->entityManager->flush();
        $teamId = $team->getId();

        $this->management->delete($team);

        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(Team::class, $teamId));
        self::assertSame(0, $this->countRows('team_member', $teamId));
        self::assertSame(0, $this->countRows('team_task_type', $teamId));
        // The developer and the type themselves are kept.
        self::assertNotNull($this->entityManager->find(Developer::class, $developer->getId()));
        self::assertNotNull($this->entityManager->find(TaskType::class, $type->getId()));
    }

    public function testATeamWithAnActiveSprintCannotBeDeleted(): void
    {
        $team = $this->persistTeam('Core');
        $this->persistSprint($team, closed: false);

        $this->assertDeletionRefused($team, TeamHasSprintsException::class);
    }

    public function testATeamWithOnlyAClosedSprintCannotBeDeleted(): void
    {
        $team = $this->persistTeam('Core');
        $this->persistSprint($team, closed: true);

        $this->assertDeletionRefused($team, TeamHasSprintsException::class);
    }

    public function testATeamWithTasksButNoSprintCannotBeDeleted(): void
    {
        $team = $this->persistTeam('Core');
        $task = $this->persistTask($team);

        $this->assertDeletionRefused($team, TeamHasTasksException::class);

        $reloadedTask = $this->entityManager->find(Task::class, $task->getId());
        self::assertNotNull($reloadedTask);
        self::assertSame($team->getId(), $reloadedTask->getTeam()->getId());
    }

    public function testAnArchivedTaskStillPreventsTheDeletion(): void
    {
        $team = $this->persistTeam('Core');
        $task = $this->persistTask($team);
        $task->archive();
        $this->entityManager->flush();

        $this->assertDeletionRefused($team, TeamHasTasksException::class);
    }

    public function testTheSprintRuleIsReportedFirstWhenTheTeamHasBothSprintsAndTasks(): void
    {
        $team = $this->persistTeam('Core');
        $this->persistTask($team);
        $this->persistSprint($team, closed: true);

        $this->assertDeletionRefused($team, TeamHasSprintsException::class);
    }

    public function testARefusedDeletionKeepsMembershipsAndTypeAssociations(): void
    {
        $team = $this->persistTeam('Core');
        $team->addMember($this->persistDeveloper('member@example.com'));
        $this->entityManager->persist(new TeamTaskType($team, $this->persistType()));
        $this->entityManager->flush();
        $this->persistTask($team);

        $this->assertDeletionRefused($team, TeamHasTasksException::class);

        self::assertSame(1, $this->countRows('team_member', $team->getId()));
        self::assertSame(1, $this->countRows('team_task_type', $team->getId()));
    }

    // ---------------------------------------------------------------- archive / reactivate

    public function testATeamThatNeverHadASprintNorATaskCannotBeArchived(): void
    {
        // TASK 127: such a team is deleted, not archived.
        $team = $this->persistTeam('Core');

        try {
            $this->management->archive($team);
            self::fail('Archiving a team that never had a sprint nor a task must be refused (delete it instead).');
        } catch (TeamNeverHadSprintException $exception) {
            self::assertInstanceOf(\DomainException::class, $exception);
            // TASK 162: the message states the actual rule (neither sprint nor task).
            self::assertSame('Team "Core" has neither a sprint nor a task and cannot be archived: delete it instead.', $exception->getMessage());
        }

        self::assertFalse($this->reload($team)->isArchived());
    }

    public function testATeamThatNeverHadASprintButHasTasksCanBeArchived(): void
    {
        // TASK 127: it cannot be deleted (tasks), so archiving is allowed.
        $team = $this->persistTeam('Core');
        $this->persistTask($team);

        $this->management->archive($team);

        self::assertTrue($this->reload($team)->isArchived());
    }

    public function testATeamWithAClosedSprintCanBeArchived(): void
    {
        $team = $this->persistTeam('Core');
        $this->persistSprint($team, closed: true);

        $this->management->archive($team);

        self::assertTrue($this->reload($team)->isArchived());
    }

    public function testATeamWithAnActiveSprintCanBeArchived(): void
    {
        $team = $this->persistTeam('Core');
        $this->persistSprint($team, closed: false);

        $this->management->archive($team);

        self::assertTrue($this->reload($team)->isArchived());
    }

    public function testArchivingIsLogicalAndDeletesNothing(): void
    {
        $team = $this->persistTeam('Core');
        $alice = $this->persistDeveloper('alice@example.com');
        $bob = $this->persistDeveloper('bob@example.com');
        $team->addMember($alice);
        $team->addMember($bob);
        $type = $this->persistType();
        $this->entityManager->persist(new TeamTaskType($team, $type));
        $this->entityManager->flush();
        $closed = $this->persistSprint($team, closed: true, number: 1);
        $active = $this->persistSprint($team, closed: false, number: 2);
        $first = $this->persistTask($team, 'First');
        $second = $this->persistTask($team, 'Second');

        $this->management->archive($team);

        $reloaded = $this->reload($team);
        self::assertTrue($reloaded->isArchived());
        self::assertSame('Core', $reloaded->getName());
        self::assertTrue($reloaded->hasMember($this->entityManager->find(Developer::class, $alice->getId())));
        self::assertTrue($reloaded->hasMember($this->entityManager->find(Developer::class, $bob->getId())));
        self::assertSame(2, $this->countRows('team_member', $team->getId()));
        self::assertSame(1, $this->countRows('team_task_type', $team->getId()));
        self::assertSame(2, $this->countRows('sprint', $team->getId()));
        self::assertSame(2, $this->countRows('task', $team->getId()));

        foreach ([$first, $second] as $task) {
            $reloadedTask = $this->entityManager->find(Task::class, $task->getId());
            self::assertNotNull($reloadedTask);
            self::assertSame($team->getId(), $reloadedTask->getTeam()->getId());
            self::assertFalse($reloadedTask->isArchived());
        }

        $reloadedActive = $this->entityManager->find(Sprint::class, $active->getId());
        self::assertNotNull($reloadedActive);
        self::assertTrue($reloadedActive->isActive());
        $reloadedClosed = $this->entityManager->find(Sprint::class, $closed->getId());
        self::assertNotNull($reloadedClosed);
        self::assertFalse($reloadedClosed->isActive());
    }

    public function testArchivingAnArchivedTeamIsIdempotent(): void
    {
        $team = $this->persistTeam('Core');
        $this->persistSprint($team, closed: true);
        $this->management->archive($team);

        $this->management->archive($team);

        self::assertTrue($this->reload($team)->isArchived());
    }

    public function testReactivationMakesTheTeamActiveAgainAndKeepsEverything(): void
    {
        $team = $this->persistTeam('Core');
        $team->addMember($this->persistDeveloper('alice@example.com'));
        $this->entityManager->flush();
        $this->persistSprint($team, closed: true);
        $this->persistTask($team);
        $this->management->archive($team);

        $this->management->reactivate($team);

        self::assertFalse($this->reload($team)->isArchived());
        self::assertSame(1, $this->countRows('team_member', $team->getId()));
        self::assertSame(1, $this->countRows('sprint', $team->getId()));
        self::assertSame(1, $this->countRows('task', $team->getId()));
    }

    public function testReactivatingAnActiveTeamIsIdempotent(): void
    {
        $team = $this->persistTeam('Core');

        $this->management->reactivate($team);

        self::assertFalse($this->reload($team)->isArchived());
    }

    public function testAReactivatedTeamCanBeArchivedAgain(): void
    {
        $team = $this->persistTeam('Core');
        $this->persistSprint($team, closed: true);
        $this->management->archive($team);
        $this->management->reactivate($team);

        $this->management->archive($team);

        self::assertTrue($this->reload($team)->isArchived());
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param class-string<\DomainException> $expected
     */
    private function assertDeletionRefused(Team $team, string $expected): void
    {
        $teamId = $team->getId();

        try {
            $this->management->delete($team);
            self::fail(\sprintf('Deleting the team must be refused with %s.', $expected));
        } catch (\DomainException $exception) {
            self::assertInstanceOf($expected, $exception);
        }

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Team::class, $teamId);
        self::assertNotNull($reloaded, 'A refused deletion must keep the team.');
        self::assertSame('Core', $reloaded->getName());
    }

    private function persistTeam(string $name): Team
    {
        $team = new Team($name);
        $this->entityManager->persist($team);
        $this->entityManager->flush();

        return $team;
    }

    private function persistDeveloper(string $email): Developer
    {
        $developer = new Developer($email, ucfirst(strstr($email, '@', true)));
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    private function persistType(): TaskType
    {
        $type = new TaskType('Team management type');
        $this->entityManager->persist($type);
        $this->entityManager->flush();

        return $type;
    }

    private function persistSprint(Team $team, bool $closed, int $number = 1): Sprint
    {
        $sprint = new Sprint($team, $number, \sprintf('Sprint %d - %s', $number, $team->getName()));
        if ($closed) {
            $sprint->close();
        }
        $this->entityManager->persist($sprint);
        $this->entityManager->flush();

        return $sprint;
    }

    private function persistTask(Team $team, string $title = 'A task'): Task
    {
        $project = new Project('Kanbai '.bin2hex(random_bytes(4)));
        $type = $this->persistType();
        $creator = $this->persistDeveloper(\sprintf('creator-%s@example.com', bin2hex(random_bytes(4))));
        $this->entityManager->persist($project);

        $task = new Task($title, $project, $team, $type, $creator);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }

    private function reload(Team $team): Team
    {
        $id = $team->getId();
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Team::class, $id);
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function countRows(string $table, ?int $teamId): int
    {
        return (int) $this->connection->fetchOne(
            \sprintf('SELECT COUNT(*) FROM %s WHERE team_id = ?', $table),
            [$teamId],
        );
    }
}
