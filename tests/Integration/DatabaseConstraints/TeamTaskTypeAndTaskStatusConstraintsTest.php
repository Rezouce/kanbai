<?php

namespace App\Tests\Integration\DatabaseConstraints;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * TASK 130: the rules of a type/team association and the initial task status are enforced
 * by the database itself, not only by PHP.
 *
 * Contract:
 * - team_task_type carries a CHECK constraint (required_approvals >= 0): any SQL INSERT/UPDATE
 *   or ORM flush that bypasses TeamTaskType::changeRequiredApprovals() with a negative value
 *   fails with SQLSTATE 23514 (check_violation); 0 stays accepted.
 * - task.status has the database default TaskStatus::ToDo->value ('todo', the stored value of
 *   the "To do" status): a direct SQL INSERT without status gets the initial status. The ORM
 *   mapping declares the same default, so doctrine:schema:validate passes.
 * - A single Doctrine migration (in src/Migrations, recognisable by its
 *   "CHECK (required_approvals >= 0)" SQL) adds both; its down() removes both, and its up()
 *   refuses to run (nothing changed) while a negative required_approvals row exists.
 *
 * Statements expected to fail are run inside a nested DBAL transaction (a savepoint under
 * DAMA), so the test transaction stays usable afterwards.
 */
final class TeamTaskTypeAndTaskStatusConstraintsTest extends KernelTestCase
{
    private const string CHECK_VIOLATION = '23514';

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

    // ------------------------------------------------- required_approvals >= 0

    public function testSqlInsertWithNegativeRequiredApprovalsFails(): void
    {
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');

        $sqlState = $this->sqlStateOfFailure(fn () => $this->connection->executeStatement(
            'INSERT INTO team_task_type (team_id, task_type_id, required_approvals, story_points_required) VALUES (?, ?, -1, true)',
            [$team->getId(), $type->getId()],
        ));

        self::assertSame(self::CHECK_VIOLATION, $sqlState);
        self::assertSame(0, $this->countAssociations($team, $type));
    }

    public function testSqlUpdateToNegativeRequiredApprovalsFails(): void
    {
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type);

        $sqlState = $this->sqlStateOfFailure(fn () => $this->connection->executeStatement(
            'UPDATE team_task_type SET required_approvals = -1 WHERE team_id = ? AND task_type_id = ?',
            [$team->getId(), $type->getId()],
        ));

        self::assertSame(self::CHECK_VIOLATION, $sqlState);
        self::assertSame(2, $this->storedRequiredApprovals($team, $type));
    }

    public function testFlushBypassingTheEntityWithNegativeRequiredApprovalsFails(): void
    {
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $association = $this->persistAssociation($team, $type);

        (new \ReflectionProperty(TeamTaskType::class, 'requiredApprovals'))->setValue($association, -1);

        $sqlState = null;
        try {
            $this->entityManager->flush();
        } catch (DriverException $exception) {
            $sqlState = $exception->getSQLState();
        }

        self::assertSame(self::CHECK_VIOLATION, $sqlState);
        self::assertSame(2, $this->storedRequiredApprovals($team, $type));
    }

    public function testZeroRequiredApprovalsIsAcceptedBySql(): void
    {
        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');

        $this->connection->executeStatement(
            'INSERT INTO team_task_type (team_id, task_type_id, required_approvals, story_points_required) VALUES (?, ?, 0, true)',
            [$team->getId(), $type->getId()],
        );

        self::assertSame(0, $this->storedRequiredApprovals($team, $type));
    }

    public function testCheckConstraintIsDeclaredOnTeamTaskType(): void
    {
        self::assertTrue($this->hasRequiredApprovalsCheck());
    }

    // ------------------------------------------------- task.status default

    public function testSqlInsertWithoutStatusGetsTheInitialToDoStatus(): void
    {
        $id = $this->insertTaskWithoutStatus();

        self::assertSame(
            TaskStatus::ToDo->value,
            $this->connection->fetchOne('SELECT status FROM task WHERE id = ?', [$id]),
        );

        $task = $this->entityManager->find(Task::class, $id);
        self::assertNotNull($task);
        self::assertSame(TaskStatus::ToDo, $task->getStatus());
    }

    public function testTaskStatusColumnHasTheToDoDefault(): void
    {
        self::assertSame(TaskStatus::ToDo->value, $this->taskStatusDefault());
    }

    // ------------------------------------------------- schema and migration

    public function testSchemaIsValid(): void
    {
        $tester = $this->runConsoleCommand('doctrine:schema:validate', []);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    public function testMigrationIsReversibleOnAPopulatedDatabase(): void
    {
        $version = $this->constraintMigrationVersion();

        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type);
        $taskId = $this->insertTaskWithoutStatus();

        $down = $this->runConsoleCommand('doctrine:migrations:execute', ['versions' => [$version], '--down' => true]);
        self::assertSame(Command::SUCCESS, $down->getStatusCode(), $down->getDisplay());
        self::assertFalse($this->hasRequiredApprovalsCheck(), 'down() removes the CHECK constraint');
        self::assertNull($this->taskStatusDefault(), 'down() removes the task.status default');
        self::assertSame(2, $this->storedRequiredApprovals($team, $type));
        self::assertSame(TaskStatus::ToDo->value, $this->connection->fetchOne('SELECT status FROM task WHERE id = ?', [$taskId]));

        $up = $this->runConsoleCommand('doctrine:migrations:execute', ['versions' => [$version], '--up' => true]);
        self::assertSame(Command::SUCCESS, $up->getStatusCode(), $up->getDisplay());
        self::assertTrue($this->hasRequiredApprovalsCheck(), 'up() restores the CHECK constraint');
        self::assertSame(TaskStatus::ToDo->value, $this->taskStatusDefault(), 'up() restores the task.status default');
        self::assertSame(2, $this->storedRequiredApprovals($team, $type));
        self::assertSame(TaskStatus::ToDo->value, $this->connection->fetchOne('SELECT status FROM task WHERE id = ?', [$taskId]));
    }

    public function testMigrationRefusesToRunWhileANegativeRequiredApprovalsRowExists(): void
    {
        $version = $this->constraintMigrationVersion();

        $team = $this->persistTeam('Core');
        $type = $this->persistType('Feature');
        $this->persistAssociation($team, $type);

        $down = $this->runConsoleCommand('doctrine:migrations:execute', ['versions' => [$version], '--down' => true]);
        self::assertSame(Command::SUCCESS, $down->getStatusCode(), $down->getDisplay());
        $this->connection->executeStatement(
            'UPDATE team_task_type SET required_approvals = -1 WHERE team_id = ? AND task_type_id = ?',
            [$team->getId(), $type->getId()],
        );

        $up = $this->runConsoleCommand('doctrine:migrations:execute', ['versions' => [$version], '--up' => true]);

        self::assertNotSame(Command::SUCCESS, $up->getStatusCode(), 'up() must not succeed while a negative required_approvals row exists');
        self::assertStringContainsString('required_approvals', $up->getDisplay(), 'the failure is about required_approvals');
        self::assertStringNotContainsString('frozen', $up->getDisplay());
        self::assertSame(-1, $this->storedRequiredApprovals($team, $type), 'existing data is left untouched');
        self::assertFalse($this->hasRequiredApprovalsCheck());
    }

    // ------------------------------------------------- helpers

    /**
     * Runs a statement expected to fail inside a savepoint and returns its SQLSTATE
     * (null when it did not fail).
     */
    private function sqlStateOfFailure(callable $statement): ?string
    {
        $this->connection->beginTransaction();
        try {
            $statement();
        } catch (DriverException $exception) {
            return $exception->getSQLState();
        } finally {
            $this->connection->rollBack();
        }

        return null;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runConsoleCommand(string $name, array $input): ApplicationTester
    {
        // A fresh kernel per command: Doctrine Migrations freezes a migration instance once it
        // has run, so a down then up in the same container would fail. The DAMA static
        // connection (and its test transaction) survives the reboot.
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);

        // Run through the application (not CommandTester) so console events are dispatched:
        // the migrations bundle hides doctrine_migration_versions from schema:validate in a
        // console.command listener.
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => $name] + $input, ['interactive' => false]);

        return $tester;
    }

    /**
     * The FQCN of the TASK 130 migration, found by its CHECK constraint SQL.
     */
    private function constraintMigrationVersion(): string
    {
        $directory = self::getContainer()->getParameter('kernel.project_dir').'/src/Migrations';
        $found = [];
        foreach (glob($directory.'/Version*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            if (1 === preg_match('/CHECK\s*\(\s*\(?\s*required_approvals\s*>=\s*0\s*\)?\s*\)/i', $source)) {
                $found[] = 'App\\Migrations\\'.basename($file, '.php');
            }
        }

        self::assertCount(1, $found, 'exactly one migration adds CHECK (required_approvals >= 0)');

        return $found[0];
    }

    private function hasRequiredApprovalsCheck(): bool
    {
        $definitions = $this->connection->fetchFirstColumn(
            "SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = 'team_task_type'::regclass AND contype = 'c'",
        );

        foreach ($definitions as $definition) {
            if (1 === preg_match('/required_approvals\s*>=\s*0/i', (string) $definition)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The task.status column default as a plain string ('todo'), or null when there is none.
     */
    private function taskStatusDefault(): ?string
    {
        $default = $this->connection->fetchOne(
            "SELECT column_default FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'task' AND column_name = 'status'",
        );

        if (null === $default || false === $default) {
            return null;
        }

        return 1 === preg_match("/^'(.*)'(::[a-z ]+)?$/i", (string) $default, $matches) ? $matches[1] : (string) $default;
    }

    private function insertTaskWithoutStatus(): int
    {
        $project = new Project('Kanbai '.$this->suffix);
        $team = $this->persistTeam('Status');
        $type = $this->persistType('Status');
        $creator = new Developer('creator-'.$this->suffix.'@example.com', 'Creator');
        $creator->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($project);
        $this->entityManager->persist($creator);
        $this->entityManager->flush();

        $this->connection->executeStatement(
            'INSERT INTO task (title, backlog_position, created_at, updated_at, project_id, team_id, type_id, creator_id)
             VALUES (?, 0, NOW(), NOW(), ?, ?, ?, ?)',
            ['Inserted without status', $project->getId(), $team->getId(), $type->getId(), $creator->getId()],
        );

        return (int) $this->connection->fetchOne('SELECT MAX(id) FROM task WHERE project_id = ?', [$project->getId()]);
    }

    private function persistTeam(string $name): Team
    {
        $team = new Team($name.' '.$this->suffix);
        $this->entityManager->persist($team);
        $this->entityManager->flush();

        return $team;
    }

    private function persistType(string $name): TaskType
    {
        $type = new TaskType($name.' '.$this->suffix);
        $this->entityManager->persist($type);
        $this->entityManager->flush();

        return $type;
    }

    private function persistAssociation(Team $team, TaskType $type): TeamTaskType
    {
        $association = new TeamTaskType($team, $type);
        $this->entityManager->persist($association);
        $this->entityManager->flush();

        return $association;
    }

    private function countAssociations(Team $team, TaskType $type): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM team_task_type WHERE team_id = ? AND task_type_id = ?',
            [$team->getId(), $type->getId()],
        );
    }

    private function storedRequiredApprovals(Team $team, TaskType $type): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT required_approvals FROM team_task_type WHERE team_id = ? AND task_type_id = ?',
            [$team->getId(), $type->getId()],
        );
    }
}
