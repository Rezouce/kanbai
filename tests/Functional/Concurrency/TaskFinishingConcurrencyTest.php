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
use App\Service\Task\McpTaskFinish;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 125: the MCP tool "finish_task" checks the archiving again under its locks, as "start_task"
 * does (McpTaskStart, TASK 075).
 *
 * Concurrency simulated with ConcurrentCommit::afterLoad(): another request commits right after
 * finish_task read the task, before it takes its locks.
 *
 * Expected behaviour:
 * - Task archived after the read: tool error "Task not found." (isError), as for a task archived
 *   before the call (TASK 062); the task is unchanged (still In progress, same assignees).
 * - Task blocked after the read: tool error, unchanged (the blocking is checked under the locks).
 * - Task deleted after the read: tool error "Task not found.".
 * - Service level: McpTaskFinish::finish() returns null for a task archived after its read.
 * - Without concurrent change, the task is moved to Done (the nominal case is also covered by
 *   AgentJourneyTest::testAnAgentFinishesItsTaskAndMovesItToDone()).
 */
final class TaskFinishingConcurrencyTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Same kernel and EntityManager for every request: the listeners of the test stay registered.
        $this->client->disableReboot();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testWithoutConcurrentChangeTheTaskIsFinished(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistInProgressTask($alice);

        $message = $this->callFinishTask($this->tokenOf($alice), $taskId);

        self::assertArrayHasKey('result', $message, json_encode($message));
        self::assertFalse($message['result']['isError'] ?? false, 'The tool must succeed: '.json_encode($message));
        self::assertSame('done', $message['result']['structuredContent']['status'] ?? null);
        $this->assertStoredState($taskId, TaskStatus::Done, [$alice->getId()], blocked: false);
    }

    public function testAnAgentFinishingATaskArchivedMeanwhileGetsTaskNotFound(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistInProgressTask($alice);
        $token = $this->tokenOf($alice);
        $race = $this->afterTaskRead($taskId, static function (Connection $connection) use ($taskId): void {
            $connection->executeStatement('UPDATE task SET archived_at = NOW() WHERE id = ?', [$taskId]);
        });

        $message = $this->callFinishTask($token, $taskId);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertToolError($message, 'Task not found.');
        $this->assertStoredState($taskId, TaskStatus::InProgress, [$alice->getId()], blocked: false);
        self::assertNotNull($this->connection()->fetchOne('SELECT archived_at FROM task WHERE id = ?', [$taskId]), 'The task stays archived.');
    }

    public function testAnAgentFinishingATaskBlockedMeanwhileIsRejected(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistInProgressTask($alice);
        $token = $this->tokenOf($alice);
        $race = $this->afterTaskRead($taskId, static function (Connection $connection) use ($taskId): void {
            $connection->executeStatement('UPDATE task SET blocked = true WHERE id = ?', [$taskId]);
        });

        $message = $this->callFinishTask($token, $taskId);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertToolError($message);
        $this->assertStoredState($taskId, TaskStatus::InProgress, [$alice->getId()], blocked: true);
    }

    public function testAnAgentFinishingATaskDeletedMeanwhileGetsTaskNotFound(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistInProgressTask($alice, inActiveSprint: false);
        $token = $this->tokenOf($alice);
        $race = $this->afterTaskRead($taskId, static function (Connection $connection) use ($taskId): void {
            $connection->executeStatement('DELETE FROM task WHERE id = ?', [$taskId]);
        });

        $message = $this->callFinishTask($token, $taskId);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the request.');
        $this->assertToolError($message, 'Task not found.');
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM task WHERE id = ?', [$taskId]));
    }

    public function testTheServiceReturnsNullForATaskArchivedAfterItsRead(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $taskId = $this->persistInProgressTask($alice);
        $race = $this->afterTaskRead($taskId, static function (Connection $connection) use ($taskId): void {
            $connection->executeStatement('UPDATE task SET archived_at = NOW() WHERE id = ?', [$taskId]);
        });
        $developer = $this->entityManager()->find(Developer::class, $alice->getId());
        self::assertNotNull($developer);

        /** @var McpTaskFinish $finish */
        $finish = static::getContainer()->get(McpTaskFinish::class);
        $result = $finish->finish($taskId, $developer);

        self::assertTrue($race->fired(), 'The concurrent change must happen during the call.');
        self::assertNull($result);
        $this->assertStoredState($taskId, TaskStatus::InProgress, [$alice->getId()], blocked: false);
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

    // ---------------------------------------------------------------- helpers: assertions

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

    // ---------------------------------------------------------------- helpers: MCP

    /**
     * Handshake then tools/call "finish_task"; returns the JSON-RPC message answering the call.
     *
     * @return array<string, mixed>
     */
    private function callFinishTask(string $token, int $taskId): array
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
            'name' => 'finish_task',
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

        return $registration->register($this->suffix.'-'.$email, $name, 'S3cret-password!');
    }

    /**
     * An unblocked In progress task of a new team, assigned to the given developer only, planned
     * in the active sprint of the team (TASK 119: only such a task changes status). The deletion
     * race keeps a backlog task ($inActiveSprint false): a task with a sprint occurrence cannot be
     * deleted (RESTRICT), and the deletion is detected under the lock, before any rule.
     */
    private function persistInProgressTask(Developer $assignee, bool $inActiveSprint = true): int
    {
        $em = $this->entityManager();
        $team = new Team('Team '.$this->suffix);
        $type = new TaskType('Feature '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $project = new Project('Project '.$this->suffix);
        $task = new Task('Finish me', $project, $team, $type, $assignee);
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
        $taskId = (int) $task->getId();

        $connection = $this->connection();
        $connection->executeStatement("UPDATE task SET status = 'in_progress' WHERE id = ?", [$taskId]);
        $connection->executeStatement('INSERT INTO task_assignment (task_id, developer_id, assigned_at) VALUES (?, ?, NOW())', [$taskId, $assignee->getId()]);
        $em->clear();

        return $taskId;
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
