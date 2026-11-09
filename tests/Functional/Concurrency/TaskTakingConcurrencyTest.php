<?php

namespace App\Tests\Functional\Concurrency;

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
use App\Service\Developer\McpTokenManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 075: two developers (or agents) taking the same task at the same time.
 *
 * "Taking" a task: the API status change To do -> In progress (PUT /api/tasks/{id}/status, which
 * assigns the actor to an unassigned task), the self-assignment (POST
 * /api/tasks/{id}/assignees/me) and the MCP tool "start_task".
 *
 * Concurrency simulated with ConcurrentCommit::afterLoad(): the first developer's request commits
 * right after the second request read the task, before the second request takes its locks. The
 * second request must then be rejected with an explicit conflict, or handled according to the
 * real (committed) state; it never overwrites the first one.
 *
 * Expected behaviour:
 * - API status change on a task already taken (In progress, assigned to Alice): 409 {"error"},
 *   status and assignees unchanged (Alice only).
 * - API status change / self-assignment on a task blocked after the read: 409 {"error"}, unchanged.
 * - API status change / self-assignment on a task deleted after the read: 404 {"error"}.
 * - MCP start_task on a task already taken by another agent, or assigned to another developer
 *   after the read: tool error (isError), nothing changed.
 * - MCP start_task on a task archived or deleted after the read: tool error "Task not found.",
 *   nothing changed (as for a task archived before the call).
 */
final class TaskTakingConcurrencyTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Same kernel and EntityManager for every request: the listeners of the test stay registered.
        $this->client->disableReboot();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---------------------------------------------------------------- API

    public function testAStatusChangeOnATaskTakenMeanwhileIsAConflict(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $taskId = $this->persistTask($alice);
        $this->loginAs('bob@example.com');
        $race = $this->afterTaskRead($taskId, $this->takenBy($alice, $taskId));

        $this->client->jsonRequest('PUT', '/api/tasks/'.$taskId.'/status', ['status' => 'in_progress']);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(409);
        $this->assertStoredState($taskId, TaskStatus::InProgress, [$alice->getId()], blocked: false);
    }

    public function testAStatusChangeOnATaskBlockedMeanwhileIsAConflict(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistTask($alice);
        $this->loginAs('alice@example.com');
        $race = $this->afterTaskRead($taskId, static function (Connection $connection) use ($taskId): void {
            $connection->executeStatement('UPDATE task SET blocked = true WHERE id = ?', [$taskId]);
        });

        $this->client->jsonRequest('PUT', '/api/tasks/'.$taskId.'/status', ['status' => 'in_progress']);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(409);
        $this->assertStoredState($taskId, TaskStatus::ToDo, [], blocked: true);
    }

    public function testASelfAssignmentOnATaskBlockedMeanwhileIsAConflict(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistTask($alice);
        $this->loginAs('alice@example.com');
        $race = $this->afterTaskRead($taskId, static function (Connection $connection) use ($taskId): void {
            $connection->executeStatement('UPDATE task SET blocked = true WHERE id = ?', [$taskId]);
        });

        $this->client->jsonRequest('POST', '/api/tasks/'.$taskId.'/assignees/me');

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(409);
        $this->assertStoredState($taskId, TaskStatus::ToDo, [], blocked: true);
    }

    public function testTwoSelfAssignmentsKeepBothDevelopersOnce(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $taskId = $this->persistTask($alice);
        $this->loginAs('bob@example.com');
        $race = $this->afterTaskRead($taskId, static function (Connection $connection) use ($taskId, $alice): void {
            $connection->executeStatement('INSERT INTO task_assignment (task_id, developer_id, assigned_at) VALUES (?, ?, NOW())', [$taskId, $alice->getId()]);
        });

        $this->client->jsonRequest('POST', '/api/tasks/'.$taskId.'/assignees/me');

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$alice->getId(), $bob->getId()], array_map(static fn (array $a): int => $a['id'], $this->responseJson()['assignees']));
        $this->assertStoredState($taskId, TaskStatus::ToDo, [$alice->getId(), $bob->getId()], blocked: false);
    }

    public function testAStatusChangeOnATaskDeletedMeanwhileIsNotFound(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistTask($alice, inActiveSprint: false);
        $this->loginAs('alice@example.com');
        $race = $this->afterTaskRead($taskId, $this->deleted($taskId));

        $this->client->jsonRequest('PUT', '/api/tasks/'.$taskId.'/status', ['status' => 'in_progress']);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(404);
        $this->assertTaskGone($taskId);
    }

    public function testASelfAssignmentOnATaskDeletedMeanwhileIsNotFound(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistTask($alice, inActiveSprint: false);
        $this->loginAs('alice@example.com');
        $race = $this->afterTaskRead($taskId, $this->deleted($taskId));

        $this->client->jsonRequest('POST', '/api/tasks/'.$taskId.'/assignees/me');

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertExplicitError(404);
        $this->assertTaskGone($taskId);
    }

    // ---------------------------------------------------------------- MCP

    public function testTheSecondAgentStartingTheSameTaskIsRejected(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $taskId = $this->persistTask($alice);
        $token = $this->tokenOf($bob);
        $race = $this->afterTaskRead($taskId, $this->takenBy($alice, $taskId));

        $message = $this->callStartTask($token, $taskId);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertToolError($message);
        $this->assertStoredState($taskId, TaskStatus::InProgress, [$alice->getId()], blocked: false);
    }

    public function testAnAgentStartingATaskAssignedMeanwhileToAnotherDeveloperIsRejected(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $taskId = $this->persistTask($alice);
        $token = $this->tokenOf($bob);
        $race = $this->afterTaskRead($taskId, static function (Connection $connection) use ($taskId, $alice): void {
            $connection->executeStatement('INSERT INTO task_assignment (task_id, developer_id, assigned_at) VALUES (?, ?, NOW())', [$taskId, $alice->getId()]);
        });

        $message = $this->callStartTask($token, $taskId);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertToolError($message);
        $this->assertStoredState($taskId, TaskStatus::ToDo, [$alice->getId()], blocked: false);
    }

    public function testAnAgentStartingATaskArchivedMeanwhileGetsTaskNotFound(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistTask($alice);
        $token = $this->tokenOf($alice);
        $race = $this->afterTaskRead($taskId, static function (Connection $connection) use ($taskId): void {
            $connection->executeStatement('UPDATE task SET archived_at = NOW() WHERE id = ?', [$taskId]);
        });

        $message = $this->callStartTask($token, $taskId);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertToolError($message, 'Task not found.');
        $this->assertStoredState($taskId, TaskStatus::ToDo, [], blocked: false);
    }

    public function testAnAgentStartingATaskDeletedMeanwhileGetsTaskNotFound(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistTask($alice, inActiveSprint: false);
        $token = $this->tokenOf($alice);
        $race = $this->afterTaskRead($taskId, $this->deleted($taskId));

        $message = $this->callStartTask($token, $taskId);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertToolError($message, 'Task not found.');
        $this->assertTaskGone($taskId);
    }

    // ---------------------------------------------------------------- helpers: races

    /**
     * @param \Closure(Connection): void $change
     */
    private function afterTaskRead(int $taskId, \Closure $change): ConcurrentCommit
    {
        // The request must hydrate the task itself (and fire the listener) when it reads it.
        $this->entityManager()->clear();

        return ConcurrentCommit::afterLoad($this->entityManager(), Task::class, $taskId, $change);
    }

    /** Alice's own start, committed: In progress, Alice assigned. */
    private function takenBy(Developer $developer, int $taskId): \Closure
    {
        $developerId = $developer->getId();

        return static function (Connection $connection) use ($taskId, $developerId): void {
            $connection->executeStatement("UPDATE task SET status = 'in_progress' WHERE id = ?", [$taskId]);
            $connection->executeStatement('INSERT INTO task_assignment (task_id, developer_id, assigned_at) VALUES (?, ?, NOW())', [$taskId, $developerId]);
        };
    }

    private function deleted(int $taskId): \Closure
    {
        return static function (Connection $connection) use ($taskId): void {
            $connection->executeStatement('DELETE FROM task WHERE id = ?', [$taskId]);
        };
    }

    // ---------------------------------------------------------------- helpers: assertions

    private function assertExplicitError(int $status): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        self::assertArrayHasKey('error', $json);
        self::assertIsString($json['error']);
        self::assertNotSame('', trim($json['error']));
    }

    /**
     * A tool error (result.isError = true) with an explicit text, never a JSON-RPC internal error.
     *
     * @param array<string, mixed> $message
     */
    private function assertToolError(array $message, ?string $text = null): void
    {
        self::assertArrayHasKey('result', $message, 'A tool error is expected, not a JSON-RPC error: '.json_encode($message));
        self::assertTrue($message['result']['isError'] ?? false, 'The tool must report an error: '.json_encode($message));
        self::assertArrayNotHasKey('structuredContent', $message['result']);
        $texts = array_map(static fn (array $content): string => (string) ($content['text'] ?? ''), $message['result']['content'] ?? []);
        self::assertNotSame('', trim(implode('', $texts)), 'The error must be explained.');
        if (null !== $text) {
            self::assertContains($text, $texts);
        }
    }

    /**
     * @param list<int|null> $assigneeIds in assignment order
     */
    private function assertStoredState(int $taskId, TaskStatus $status, array $assigneeIds, bool $blocked): void
    {
        $row = $this->connection()->fetchAssociative('SELECT status, blocked FROM task WHERE id = ?', [$taskId]);
        self::assertIsArray($row, 'The task must still exist.');
        self::assertSame($status->value, $row['status']);
        self::assertSame($blocked, (bool) $row['blocked']);
        self::assertSame(
            $assigneeIds,
            array_map('intval', $this->connection()->fetchFirstColumn('SELECT developer_id FROM task_assignment WHERE task_id = ? ORDER BY assigned_at, id', [$taskId])),
        );
    }

    private function assertTaskGone(int $taskId): void
    {
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM task WHERE id = ?', [$taskId]));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM task_assignment WHERE task_id = ?', [$taskId]));
    }

    // ---------------------------------------------------------------- helpers: MCP

    /**
     * Handshake then tools/call "start_task"; returns the JSON-RPC message answering the call.
     *
     * @return array<string, mixed>
     */
    private function callStartTask(string $token, int $taskId): array
    {
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'kanbai-test', 'version' => '1.0.0'],
        ]], $headers);
        self::assertResponseIsSuccessful();

        $sessionId = $this->client->getResponse()->headers->get('Mcp-Session-Id');
        if (null !== $sessionId) {
            $headers['HTTP_MCP_SESSION_ID'] = $sessionId;
        }

        $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $headers);
        $this->send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [
            'name' => 'start_task',
            'arguments' => ['id' => $taskId],
        ]], $headers);

        foreach ($this->responseMessages() as $message) {
            if (($message['id'] ?? null) === 2) {
                return $message;
            }
        }

        self::fail('No JSON-RPC response with id 2: '.$this->client->getResponse()->getContent());
    }

    /**
     * @param array<string, mixed>  $message
     * @param array<string, string> $server
     */
    private function send(array $message, array $server): void
    {
        $this->client->request('POST', '/mcp', [], [], $server + [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
        ], json_encode($message, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function responseMessages(): array
    {
        $content = trim((string) $this->client->getResponse()->getContent());
        if (str_starts_with($content, '{')) {
            return [json_decode($content, true, 512, \JSON_THROW_ON_ERROR)];
        }

        $messages = [];
        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            if (str_starts_with($line, 'data:')) {
                $messages[] = json_decode(trim(substr($line, \strlen('data:'))), true, 512, \JSON_THROW_ON_ERROR);
            }
        }

        return $messages;
    }

    private function tokenOf(Developer $developer): string
    {
        /** @var McpTokenManager $tokens */
        $tokens = static::getContainer()->get(McpTokenManager::class);

        return $tokens->reveal($developer);
    }

    // ---------------------------------------------------------------- helpers: fixtures

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($this->suffix.'-'.$email, $name, self::PASSWORD);
    }

    private function loginAs(string $email): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->jsonRequest('POST', '/api/login', ['email' => $this->suffix.'-'.$email, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * An unassigned, unblocked To do task of a new team (type associated, no approval required),
     * planned in the active sprint of the team (TASK 119: only such a task changes status). The
     * deletion races keep a backlog task ($inActiveSprint false): a task with a sprint occurrence
     * cannot be deleted (RESTRICT), and the deletion is detected under the lock, before any rule.
     */
    private function persistTask(Developer $creator, bool $inActiveSprint = true): int
    {
        $em = $this->entityManager();
        $team = new Team('Team '.$this->suffix);
        $type = new TaskType('Feature '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $project = new Project('Project '.$this->suffix);
        $task = new Task('Take me', $project, $team, $type, $creator);
        foreach ([$team, $type, $association, $project, $task] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        if ($inActiveSprint) {
            $sprint = new Sprint($team, 1, 'Sprint '.$this->suffix);
            $em->persist($sprint);
            $em->flush();
            $em->persist(SprintOccurrence::planned($sprint, $task, null));
            $em->flush();
        }

        return (int) $task->getId();
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return array<mixed>
     */
    private function responseJson(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
