<?php

namespace App\Tests\Integration\Sprint;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * TASK 177: the occurrences added during a sprint before the TASK 122 (status_at_start NULL) get a
 * status at start from a data migration.
 *
 * Contract:
 * - A single Doctrine migration in src/Migrations, recognisable by "TASK 177" in its source.
 * - up(): every occurrence whose status_at_start is NULL gets
 *   - 'todo' when it is the first participation of the task (no occurrence of the task in a sprint
 *     started earlier),
 *   - otherwise the status_at_end of the previous participation (the occurrence of the task in the
 *     sprint started just before);
 *   then the column becomes NOT NULL. Rows already filled are left untouched.
 * - down(): the column becomes nullable again and only the rows the up() filled are set back to NULL:
 *   occurrences added after the sprint start (added_after_start) before the TASK 122 (added_at earlier
 *   than 2026-11-09 15:31:10 UTC, date of the TASK 122 implementation). Other rows are untouched.
 * - The migrated rows are read through the ORM (SprintOccurrence::getStatusAtStart()).
 */
final class StatusAtStartBackfillMigrationTest extends KernelTestCase
{
    /** Before the TASK 122: occurrences added during a sprint had no status at start. */
    private const string BEFORE_TASK_122 = '2026-11-01 10:00:00+00';

    /** After the TASK 122: occurrences added during a sprint have a status at start. */
    private const string AFTER_TASK_122 = '2026-11-12 10:00:00+00';

    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private string $suffix;
    private Project $project;
    private Team $team;
    private TaskType $type;
    private Developer $creator;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->suffix = bin2hex(random_bytes(4));

        $this->project = new Project('Kanbai '.$this->suffix);
        $this->team = new Team('Backend '.$this->suffix);
        $this->type = new TaskType('Type '.$this->suffix);
        $this->creator = new Developer('creator-'.$this->suffix.'@example.com', 'Creator');
        $this->creator->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($this->project);
        $this->entityManager->persist($this->team);
        $this->entityManager->persist($this->type);
        $this->entityManager->persist($this->creator);
        $this->entityManager->flush();
    }

    public function testUpFillsTheStatusAtStartOfOldOccurrencesAndDownRestoresThem(): void
    {
        $version = $this->backfillMigrationVersion();

        // Make the database look like before the TASK 177 (nullable column).
        $this->runMigration($version, '--down');
        self::assertTrue($this->statusAtStartIsNullable(), 'down() makes status_at_start nullable');

        $sprint1 = $this->insertSprint(1, '2026-10-01 08:00:00+00', '2026-10-14 17:00:00+00');
        $sprint2 = $this->insertSprint(2, '2026-10-15 08:00:00+00', '2026-10-28 17:00:00+00');
        $sprint3 = $this->insertSprint(3, '2026-10-29 08:00:00+00', null);

        // First participation, added during the sprint before the TASK 122.
        $first = $this->insertTask('First participation');
        $firstOccurrence = $this->insertOccurrence($sprint2, $first, true, self::BEFORE_TASK_122, null, 'not_planned', null);

        // Second participation: previous one ended In progress.
        $second = $this->insertTask('Second participation');
        $this->insertOccurrence($sprint1, $second, false, '2026-10-01 08:00:00+00', 'todo', 'done', 'in_progress');
        $secondOccurrence = $this->insertOccurrence($sprint2, $second, true, self::BEFORE_TASK_122, null, 'not_planned', null);

        // Third participation: the previous one is the immediately preceding sprint, not the first one.
        // Occurrences inserted out of order to make sure the order comes from the sprints.
        $third = $this->insertTask('Third participation');
        $thirdOccurrence = $this->insertOccurrence($sprint3, $third, true, self::BEFORE_TASK_122, null, 'not_planned', null);
        $this->insertOccurrence($sprint2, $third, false, '2026-10-15 08:00:00+00', 'in_progress', 'done', 'todo');
        $this->insertOccurrence($sprint1, $third, false, '2026-10-01 08:00:00+00', 'todo', 'done', 'in_progress');

        // Added during a sprint after the TASK 122: already filled, never touched.
        $recent = $this->insertTask('Added after TASK 122');
        $recentOccurrence = $this->insertOccurrence($sprint3, $recent, true, self::AFTER_TASK_122, 'in_progress', 'not_planned', null);

        // Planned at the start of a sprint: always had a status at start, never touched.
        $planned = $this->insertTask('Planned');
        $plannedOccurrence = $this->insertOccurrence($sprint2, $planned, false, '2026-10-15 08:00:00+00', 'in_progress', 'done', 'done');

        $this->runMigration($version, '--up');

        self::assertFalse($this->statusAtStartIsNullable(), 'up() makes status_at_start NOT NULL');
        self::assertSame('todo', $this->storedStatusAtStart($firstOccurrence));
        self::assertSame('in_progress', $this->storedStatusAtStart($secondOccurrence));
        self::assertSame('todo', $this->storedStatusAtStart($thirdOccurrence));
        self::assertSame('in_progress', $this->storedStatusAtStart($recentOccurrence));
        self::assertSame('in_progress', $this->storedStatusAtStart($plannedOccurrence));

        $this->entityManager->clear();
        self::assertSame(TaskStatus::ToDo, $this->entityManager->find(SprintOccurrence::class, $firstOccurrence)?->getStatusAtStart());
        self::assertSame(TaskStatus::InProgress, $this->entityManager->find(SprintOccurrence::class, $secondOccurrence)?->getStatusAtStart());

        $this->runMigration($version, '--down');

        self::assertTrue($this->statusAtStartIsNullable(), 'down() makes status_at_start nullable again');
        self::assertNull($this->storedStatusAtStart($firstOccurrence), 'down() restores the rows filled by up()');
        self::assertNull($this->storedStatusAtStart($secondOccurrence));
        self::assertNull($this->storedStatusAtStart($thirdOccurrence));
        self::assertSame('in_progress', $this->storedStatusAtStart($recentOccurrence), 'down() leaves rows created after the TASK 122');
        self::assertSame('in_progress', $this->storedStatusAtStart($plannedOccurrence), 'down() leaves planned rows');

        $this->runMigration($version, '--up');
        self::assertFalse($this->statusAtStartIsNullable());
    }

    public function testMigrationRunsOnADatabaseWithoutOccurrences(): void
    {
        $version = $this->backfillMigrationVersion();

        $this->runMigration($version, '--down');
        self::assertTrue($this->statusAtStartIsNullable());

        $this->runMigration($version, '--up');
        self::assertFalse($this->statusAtStartIsNullable());
    }

    public function testSchemaIsValidAfterTheMigration(): void
    {
        $tester = $this->runConsoleCommand('doctrine:schema:validate', []);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    // ------------------------------------------------- helpers

    private function runMigration(string $version, string $direction): void
    {
        $tester = $this->runConsoleCommand('doctrine:migrations:execute', ['versions' => [$version], $direction => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runConsoleCommand(string $name, array $input): ApplicationTester
    {
        // A fresh kernel per command: Doctrine Migrations freezes a migration instance once it has
        // run. The DAMA static connection (and its test transaction) survives the reboot.
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);

        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => $name] + $input, ['interactive' => false]);

        return $tester;
    }

    private function backfillMigrationVersion(): string
    {
        $directory = self::getContainer()->getParameter('kernel.project_dir').'/src/Migrations';
        $found = [];
        foreach (glob($directory.'/Version*.php') ?: [] as $file) {
            if (str_contains((string) file_get_contents($file), 'TASK 177')) {
                $found[] = 'App\\Migrations\\'.basename($file, '.php');
            }
        }

        self::assertCount(1, $found, 'exactly one migration mentions TASK 177');

        return $found[0];
    }

    private function statusAtStartIsNullable(): bool
    {
        return 'YES' === $this->connection->fetchOne(
            "SELECT is_nullable FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'sprint_occurrence' AND column_name = 'status_at_start'",
        );
    }

    private function storedStatusAtStart(int $occurrenceId): ?string
    {
        $value = $this->connection->fetchOne('SELECT status_at_start FROM sprint_occurrence WHERE id = ?', [$occurrenceId]);

        return false === $value ? null : $value;
    }

    private function insertSprint(int $number, string $startedAt, ?string $endedAt): int
    {
        return (int) $this->connection->fetchOne(
            'INSERT INTO sprint (number, name, started_at, ended_at, team_id) VALUES (?, ?, ?, ?, ?) RETURNING id',
            [$number, sprintf('Sprint %d', $number), $startedAt, $endedAt, $this->team->getId()],
        );
    }

    private function insertTask(string $title): int
    {
        // The kernel (and the EntityManager) is rebooted by each migration run: use references.
        $task = new Task(
            $title,
            $this->entityManager->getReference(Project::class, $this->project->getId()),
            $this->entityManager->getReference(Team::class, $this->team->getId()),
            $this->entityManager->getReference(TaskType::class, $this->type->getId()),
            $this->entityManager->getReference(Developer::class, $this->creator->getId()),
        );
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return (int) $task->getId();
    }

    private function insertOccurrence(
        int $sprintId,
        int $taskId,
        bool $addedAfterStart,
        string $addedAt,
        ?string $statusAtStart,
        string $expectedStatus,
        ?string $statusAtEnd,
    ): int {
        return (int) $this->connection->fetchOne(
            'INSERT INTO sprint_occurrence (added_after_start, added_at, status_at_start, expected_status, status_at_end, sprint_id, task_id, type_at_entry_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [$addedAfterStart ? 'true' : 'false', $addedAt, $statusAtStart, $expectedStatus, $statusAtEnd, $sprintId, $taskId, $this->type->getId()],
        );
    }
}
