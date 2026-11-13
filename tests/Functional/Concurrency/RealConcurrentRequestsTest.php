<?php

namespace App\Tests\Functional\Concurrency;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Developer\DeveloperRegistration;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

/**
 * TASK 136: really concurrent requests (not the ConcurrentCommit simulation), on the real test
 * database.
 *
 * Mechanism: two worker processes (Process/http_request_worker.php), each one with its own
 * kernel and database connection, log in, then wait for a barrier (a "go" file). The test holds
 * the team row lock (SELECT ... FOR UPDATE in its own transaction) when it opens the barrier, so
 * that both requests are in flight together and wait on the same lock: the test waits until both
 * backends are blocked (directly or behind each other) by its transaction (pg_locks /
 * pg_blocking_pids), which proves the requests really contend, then commits and lets them race.
 *
 * Isolation: the worker processes cannot see a DAMA transaction, so this class skips it
 * (#[SkipDatabaseRollback]): the fixtures are committed for real, with unique names (random
 * suffix), and deleted explicitly in tearDown(), success or failure.
 *
 * Slow (two PHP processes booting a kernel per test): groups "slow" and "real-concurrency". Run
 * by the default suite (CI included); alone: php bin/phpunit --group real-concurrency; excluded
 * with --exclude-group real-concurrency.
 *
 * Expected behaviour:
 * - take (PUT /api/tasks/{id}/status in_progress, which assigns the actor) of the same To do,
 *   unassigned task of the active sprint by Alice and Bob at the same time: exactly one 200 and
 *   one 409 {"error"}; the task is In progress with the winner as only assignee.
 * - start of a sprint (POST /api/teams/{id}/sprints) for the same team by two developers at the
 *   same time (two different ready backlog tasks): exactly one 201 and one 409 {"error"} (team
 *   with an active sprint); one active sprint only, with the winner's task only.
 */
#[SkipDatabaseRollback]
#[Group('slow')]
#[Group('real-concurrency')]
final class RealConcurrentRequestsTest extends KernelTestCase
{
    private const string PASSWORD = 'S3cret-password!';
    private const float READY_TIMEOUT = 120.0;
    private const float CONTENTION_TIMEOUT = 30.0;
    private const float FINISH_TIMEOUT = 60.0;

    private string $suffix;
    private string $goFile;
    /** @var list<Process> */
    private array $processes = [];
    /** @var list<int> */
    private array $developerIds = [];
    /** @var list<string> attachment files stored by the fixtures */
    private array $storedFiles = [];
    /** @var list<int> */
    private array $teamIds = [];
    /** @var list<int> */
    private array $typeIds = [];
    /** @var list<int> */
    private array $projectIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->suffix = bin2hex(random_bytes(4));
        $this->goFile = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'kanbai-task136-go-'.$this->suffix;
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if ($process->isRunning()) {
                $process->stop(0);
            }
        }
        if (is_file($this->goFile)) {
            unlink($this->goFile);
        }
        foreach ($this->storedFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $connection = $this->connection();
        while ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        $this->cleanUp($connection);

        parent::tearDown();
    }

    public function testOnlyOneOfTwoConcurrentTakesOfTheSameTaskSucceeds(): void
    {
        $alice = $this->register('alice', 'Alice');
        $bob = $this->register('bob', 'Bob');
        [$team, $type] = $this->newTeam();
        $task = $this->persistTask($team, $type, $alice, 0);
        $this->persistActiveSprint($team, $task);
        $taskId = (int) $task->getId();
        $body = ['status' => 'in_progress'];

        $results = $this->race((int) $team->getId(), [
            'alice' => $this->spec($alice, 'PUT', '/api/tasks/'.$taskId.'/status', $body),
            'bob' => $this->spec($bob, 'PUT', '/api/tasks/'.$taskId.'/status', $body),
        ]);

        [$winner, $loser] = $this->winnerAndLoser($results, 200);
        $this->assertExplicitConflict($results[$loser]);
        $winnerId = 'alice' === $winner ? $alice->getId() : $bob->getId();
        self::assertSame('in_progress', $this->connection()->fetchOne('SELECT status FROM task WHERE id = ?', [$taskId]));
        self::assertSame(
            [$winnerId],
            array_map('intval', $this->connection()->fetchFirstColumn('SELECT developer_id FROM task_assignment WHERE task_id = ?', [$taskId])),
            'The task has exactly one assignee: the developer whose take succeeded.',
        );
    }

    public function testOnlyOneOfTwoConcurrentSprintStartsOfTheSameTeamSucceeds(): void
    {
        $alice = $this->register('alice', 'Alice');
        $bob = $this->register('bob', 'Bob');
        [$team, $type] = $this->newTeam();
        $aliceTask = $this->persistTask($team, $type, $alice, 0);
        $bobTask = $this->persistTask($team, $type, $alice, 1);
        $teamId = (int) $team->getId();
        $payload = static fn (Task $task): array => [
            'tasks' => [['taskId' => $task->getId(), 'storyPoints' => 3]],
            'confirmMissingStoryPoints' => true,
            'confirmCapacityWarning' => true,
        ];

        $results = $this->race($teamId, [
            'alice' => $this->spec($alice, 'POST', '/api/teams/'.$teamId.'/sprints', $payload($aliceTask)),
            'bob' => $this->spec($bob, 'POST', '/api/teams/'.$teamId.'/sprints', $payload($bobTask)),
        ]);

        [$winner, $loser] = $this->winnerAndLoser($results, 201);
        $this->assertExplicitConflict($results[$loser]);
        $sprintIds = array_map('intval', $this->connection()->fetchFirstColumn('SELECT id FROM sprint WHERE team_id = ?', [$teamId]));
        self::assertCount(1, $sprintIds, 'The team has exactly one sprint: the winner\'s one.');
        self::assertNull($this->connection()->fetchOne('SELECT ended_at FROM sprint WHERE id = ?', [$sprintIds[0]]));
        $winnerTaskId = 'alice' === $winner ? $aliceTask->getId() : $bobTask->getId();
        self::assertSame(
            [$winnerTaskId],
            array_map('intval', $this->connection()->fetchFirstColumn('SELECT task_id FROM sprint_occurrence WHERE sprint_id = ?', [$sprintIds[0]])),
        );
        $created = json_decode($results[$winner]['body'], true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame($sprintIds[0], $created['id']);
    }

    /**
     * TASK 154: deleting a direct attachment of a Ready backlog task resets its approvals; an
     * approval given at the same time is serialized with that reset. Whatever the order, Carol's
     * prior approval is gone and Bob's one is either recorded after the reset or erased by it.
     */
    public function testAnApprovalConcurrentWithAnAttachmentDeletionIsSerializedWithTheReset(): void
    {
        $alice = $this->register('alice', 'Alice');
        $bob = $this->register('bob', 'Bob');
        $carol = $this->register('carol', 'Carol');
        [$team, $type] = $this->newTeam(requiredApprovals: 1);
        $task = $this->persistTask($team, $type, $alice, 0);
        $task->approve($carol);
        $this->entityManager()->flush();
        /** @var AttachmentStorage $storage */
        $storage = static::getContainer()->get(AttachmentStorage::class);
        $attachment = $storage->storeForTask($task, $alice, 'notes.txt', 'notes');
        $this->storedFiles[] = $storage->path($attachment);
        $taskId = (int) $task->getId();
        $attachmentId = (int) $attachment->getId();

        $results = $this->race((int) $team->getId(), [
            'deletion' => $this->spec($alice, 'DELETE', '/api/attachments/'.$attachmentId, null),
            'approval' => $this->spec($bob, 'POST', '/api/tasks/'.$taskId.'/approval', null),
        ], $taskId);

        self::assertSame(204, $results['deletion']['status'], json_encode($results['deletion']));
        self::assertSame(200, $results['approval']['status'], json_encode($results['approval']));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM attachment WHERE id = ?', [$attachmentId]));
        $approvers = array_map('intval', $this->connection()->fetchFirstColumn('SELECT developer_id FROM approval WHERE task_id = ?', [$taskId]));
        self::assertNotContains($carol->getId(), $approvers, 'The approval given before the deletion is reset.');
        self::assertContains($approvers, [[], [$bob->getId()]], 'Bob\'s approval is either erased by the reset or recorded after it: '.json_encode($approvers));
    }

    // ---------------------------------------------------------------- race

    /**
     * Runs the requests in parallel worker processes and returns their results by name.
     *
     * @param array<string, array<string, mixed>> $specs
     *
     * @return array<string, array{status: int, body: string}>
     */
    private function race(int $teamId, array $specs, ?int $taskId = null): array
    {
        $workers = [];
        foreach ($specs as $name => $spec) {
            $process = new Process(
                [\PHP_BINARY, __DIR__.'/Process/http_request_worker.php', base64_encode(json_encode($spec, \JSON_THROW_ON_ERROR))],
                \dirname(__DIR__, 3),
                ['APP_ENV' => 'test', 'SHELL_VERBOSITY' => '-1'],
                null,
                self::READY_TIMEOUT + self::CONTENTION_TIMEOUT + self::FINISH_TIMEOUT,
            );
            $process->start();
            $this->processes[] = $process;
            $workers[$name] = $process;
        }

        // 1. Both workers booted and logged in.
        $this->waitUntil(
            static fn (): bool => array_all($workers, static fn (Process $p): bool => str_contains($p->getOutput(), "READY\n")),
            self::READY_TIMEOUT,
            'The workers are not ready',
            $workers,
        );

        // 2. Hold the team row lock, then open the barrier: both requests start and wait on it.
        $connection = $this->connection();
        $connection->beginTransaction();
        $connection->fetchOne('SELECT id FROM team WHERE id = ? FOR UPDATE', [$teamId]);
        if (null !== $taskId) {
            // Requests that lock the task row only (e.g. approvals) wait on it.
            $connection->fetchOne('SELECT id FROM task WHERE id = ? FOR UPDATE', [$taskId]);
        }
        touch($this->goFile);
        $this->waitUntil(
            fn (): bool => $this->blockedBackendCount() >= \count($workers),
            self::CONTENTION_TIMEOUT,
            'The requests did not wait together on the team lock (no real contention)',
            $workers,
        );

        // 3. Release: the requests race for real.
        $connection->commit();
        $this->waitUntil(
            static fn (): bool => array_all($workers, static fn (Process $p): bool => !$p->isRunning()),
            self::FINISH_TIMEOUT,
            'The workers did not finish',
            $workers,
        );

        $results = [];
        foreach ($workers as $name => $process) {
            self::assertSame(0, $process->getExitCode(), $name.' worker failed: '.$this->describe($process));
            self::assertSame(1, preg_match('/^RESULT (.+)$/m', $process->getOutput(), $matches), $name.' worker gave no result: '.$this->describe($process));
            $results[$name] = json_decode($matches[1], true, 512, \JSON_THROW_ON_ERROR);
        }

        return $results;
    }

    /**
     * Backends blocked by the test's transaction, directly or behind another blocked backend
     * (the second waiter of a row lock waits on the first one's tuple lock).
     */
    private function blockedBackendCount(): int
    {
        return (int) $this->connection()->fetchOne(<<<'SQL'
            WITH RECURSIVE waiting AS (
                SELECT DISTINCT pid FROM pg_locks WHERE NOT granted
            ), blocked(pid) AS (
                SELECT w.pid FROM waiting w WHERE pg_backend_pid() = ANY(pg_blocking_pids(w.pid))
                UNION
                SELECT w.pid FROM waiting w JOIN blocked b ON b.pid = ANY(pg_blocking_pids(w.pid))
            )
            SELECT COUNT(*) FROM blocked
            SQL);
    }

    /**
     * @param \Closure(): bool       $condition
     * @param array<string, Process> $workers
     */
    private function waitUntil(\Closure $condition, float $timeout, string $message, array $workers): void
    {
        $deadline = microtime(true) + $timeout;
        while (!$condition()) {
            foreach ($workers as $name => $process) {
                if (!$process->isRunning() && 0 !== $process->getExitCode()) {
                    self::fail($message.': '.$name.' worker failed: '.$this->describe($process));
                }
            }
            if (microtime(true) > $deadline) {
                $details = array_map(fn (Process $p): string => $this->describe($p), $workers);
                self::fail($message.' after '.$timeout.' s: '.json_encode($details));
            }
            usleep(20_000);
        }
    }

    private function describe(Process $process): string
    {
        return 'exit '.var_export($process->isRunning() ? null : $process->getExitCode(), true)
            .', stdout: '.trim($process->getOutput()).', stderr: '.trim($process->getErrorOutput());
    }

    /**
     * @param array<string, array{status: int, body: string}> $results
     *
     * @return array{string, string} the names of the winner and of the loser
     */
    private function winnerAndLoser(array $results, int $successStatus): array
    {
        $statuses = array_map(static fn (array $result): int => $result['status'], $results);
        $sorted = array_values($statuses);
        sort($sorted);
        self::assertSame(
            [$successStatus, 409],
            $sorted,
            'Exactly one request succeeds, the other one is a conflict: '.json_encode($results),
        );
        $winner = (string) array_search($successStatus, $statuses, true);
        $loser = (string) array_search(409, $statuses, true);

        return [$winner, $loser];
    }

    /**
     * @param array{status: int, body: string} $result
     */
    private function assertExplicitConflict(array $result): void
    {
        self::assertSame(409, $result['status']);
        $json = json_decode($result['body'], true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertArrayHasKey('error', $json);
        self::assertIsString($json['error']);
        self::assertNotSame('', trim($json['error']));
    }

    /**
     * @param array<mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function spec(Developer $developer, string $method, string $uri, ?array $body): array
    {
        return [
            'email' => $developer->getEmail(),
            'password' => self::PASSWORD,
            'method' => $method,
            'uri' => $uri,
            'body' => $body,
            'goFile' => $this->goFile,
            'timeout' => self::READY_TIMEOUT + self::CONTENTION_TIMEOUT,
        ];
    }

    // ---------------------------------------------------------------- fixtures (committed)

    private function register(string $name, string $displayName): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $developer = $registration->register($this->suffix.'-'.$name.'@example.com', $displayName, self::PASSWORD);
        $this->developerIds[] = (int) $developer->getId();

        return $developer;
    }

    /**
     * A team with one type associated (no approval required, story points not required): its
     * tasks are Ready for work.
     *
     * @return array{Team, TaskType}
     */
    private function newTeam(int $requiredApprovals = 0): array
    {
        $em = $this->entityManager();
        $team = new Team('Race team '.$this->suffix);
        $type = new TaskType('Race type '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $association->changeStoryPointsRequired(false);
        $em->persist($team);
        $em->persist($type);
        $em->persist($association);
        $em->flush();
        $this->teamIds[] = (int) $team->getId();
        $this->typeIds[] = (int) $type->getId();

        return [$team, $type];
    }

    /** An unassigned, unblocked To do backlog task, 3 story points. */
    private function persistTask(Team $team, TaskType $type, Developer $creator, int $position): Task
    {
        $em = $this->entityManager();
        $project = new Project('Race project '.$this->suffix.' '.$position);
        $task = new Task('Race task '.$position, $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
        $task->setStoryPoints(3.0);
        $em->persist($project);
        $em->persist($task);
        $em->flush();
        $this->projectIds[] = (int) $project->getId();

        return $task;
    }

    private function persistActiveSprint(Team $team, Task $task): void
    {
        $em = $this->entityManager();
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$team->getName());
        $em->persist($sprint);
        $em->flush();
        $em->persist(SprintOccurrence::planned($sprint, $task, 3.0));
        $em->flush();
    }

    /**
     * Explicit cleanup (no DAMA rollback for this class), in foreign key order.
     */
    private function cleanUp(Connection $connection): void
    {
        $ints = ArrayParameterType::INTEGER;
        if ([] !== $this->teamIds) {
            $taskIds = 'SELECT id FROM task WHERE team_id IN (?)';
            $connection->executeStatement('DELETE FROM attachment WHERE task_id IN ('.$taskIds.')', [$this->teamIds], [$ints]);
            $connection->executeStatement('DELETE FROM approval WHERE task_id IN ('.$taskIds.')', [$this->teamIds], [$ints]);
            $connection->executeStatement('DELETE FROM comment WHERE task_id IN ('.$taskIds.')', [$this->teamIds], [$ints]);
            $connection->executeStatement('DELETE FROM sprint_occurrence WHERE task_id IN ('.$taskIds.') OR sprint_id IN (SELECT id FROM sprint WHERE team_id IN (?))', [$this->teamIds, $this->teamIds], [$ints, $ints]);
            $connection->executeStatement('DELETE FROM sprint WHERE team_id IN (?)', [$this->teamIds], [$ints]);
            $connection->executeStatement('DELETE FROM task WHERE team_id IN (?)', [$this->teamIds], [$ints]);
            $connection->executeStatement('DELETE FROM team_task_type WHERE team_id IN (?)', [$this->teamIds], [$ints]);
            $connection->executeStatement('DELETE FROM team WHERE id IN (?)', [$this->teamIds], [$ints]);
        }
        if ([] !== $this->typeIds) {
            $connection->executeStatement('DELETE FROM task_type WHERE id IN (?)', [$this->typeIds], [$ints]);
        }
        if ([] !== $this->projectIds) {
            $connection->executeStatement('DELETE FROM project WHERE id IN (?)', [$this->projectIds], [$ints]);
        }
        if ([] !== $this->developerIds) {
            $connection->executeStatement('DELETE FROM invitation WHERE invited_by_id IN (?)', [$this->developerIds], [$ints]);
            $connection->executeStatement('DELETE FROM developer WHERE id IN (?)', [$this->developerIds], [$ints]);
        }
        $this->teamIds = $this->typeIds = $this->projectIds = $this->developerIds = [];
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
