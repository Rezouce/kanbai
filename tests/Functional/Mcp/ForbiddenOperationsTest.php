<?php

namespace App\Tests\Functional\Mcp;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 068: the MCP server exposes only the defined operations, and nothing else.
 *
 * - tools/list returns exactly the documented tools (no title, description, DoD, story points,
 *   project/team/type, assignee, approval, unblock, deletion or sprint closing tool).
 * - Calling a name that is not a tool is refused (JSON-RPC error or tool error), nothing changes.
 * - Existing tools refuse any argument they do not define (identity, status, title, assignees,
 *   story points, author, ...): the input schemas are closed (additionalProperties: false) and
 *   nothing is changed.
 * - TASK 105: get_attachment only reads; files reach a task only through create_task (description,
 *   DoD or direct attachment of the new task) and add_comment, never the DoD of an existing task.
 * - The MCP token is not accepted by the JSON API: the API firewall ("main") has no bearer
 *   authenticator, so an agent cannot reach an internal operation by calling /api directly.
 *
 * "Refused" means a JSON-RPC error, or a tool result with isError = true, without structuredContent.
 */
final class ForbiddenOperationsTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    /** The tools of the MCP server, as documented in docs/mcp.md. */
    private const array EXPECTED_TOOLS = [
        'add_comment',
        'create_task',
        'finish_task',
        'get_attachment',
        'get_task',
        'list_available_tasks',
        'prepare_task_creation',
        'start_task',
    ];

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ------------------------------------------------------------------ the tool surface

    public function testToolListIsExactlyTheDocumentedSet(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');

        $message = $this->rpc($this->tokenOf($alice), 'tools/list', new \stdClass());

        self::assertArrayHasKey('result', $message, 'tools/list must succeed: '.json_encode($message));
        $names = array_column($message['result']['tools'] ?? [], 'name');
        sort($names);
        self::assertSame(self::EXPECTED_TOOLS, $names);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forbiddenToolNames(): iterable
    {
        yield 'update the title' => ['update_title'];
        yield 'update the task' => ['update_task'];
        yield 'update the description' => ['update_description'];
        yield 'update the DoD' => ['update_dod'];
        yield 'update the story points' => ['set_story_points'];
        yield 'change the project' => ['change_project'];
        yield 'change the team' => ['change_team'];
        yield 'change the type' => ['change_type'];
        yield 'assign a developer' => ['assign_task'];
        yield 'approve' => ['approve_task'];
        yield 'withdraw an approval' => ['withdraw_approval'];
        yield 'unblock' => ['unblock_task'];
        yield 'block' => ['block_task'];
        yield 'delete' => ['delete_task'];
        yield 'close the sprint' => ['close_sprint'];
        yield 'change the identity' => ['switch_developer'];
        yield 'rotate the MCP token' => ['rotate_mcp_token'];
    }

    #[DataProvider('forbiddenToolNames')]
    public function testForbiddenToolIsNotCallable(string $name): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, TaskStatus::ToDo);

        $message = $this->rpc($this->tokenOf($alice), 'tools/call', [
            'name' => $name,
            'arguments' => ['id' => $task->getId(), 'title' => 'Hacked', 'status' => 'done', 'storyPoints' => 8],
        ]);

        $this->assertRefused($message);
        $this->assertStoredState($task, 'Start me', TaskStatus::ToDo, []);
    }

    // ------------------------------------------------------------------ closed argument schemas

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function extraArguments(): iterable
    {
        yield 'start_task with a title' => ['start_task', ['id' => 0, 'title' => 'Hacked']];
        yield 'start_task with an assignee' => ['start_task', ['id' => 0, 'assignees' => [1]]];
        yield 'start_task with a status' => ['start_task', ['id' => 0, 'status' => 'done']];
        yield 'finish_task with a status' => ['finish_task', ['id' => 0, 'status' => 'todo']];
        yield 'finish_task with story points' => ['finish_task', ['id' => 0, 'storyPoints' => 3]];
        yield 'list_available_tasks with a developer id' => ['list_available_tasks', ['developerId' => 1]];
        yield 'add_comment with an author' => ['add_comment', ['id' => 0, 'content' => self::DOC, 'author' => 1]];
        yield 'add_comment with the anonymized flag' => ['add_comment', ['id' => 0, 'content' => self::DOC, 'anonymized' => true]];
        yield 'add_comment with a creator' => ['add_comment', ['id' => 0, 'content' => self::DOC, 'creator' => 1]];
        yield 'add_comment with a file context' => ['add_comment', ['id' => 0, 'content' => self::DOC, 'files' => [['name' => 'a.txt', 'data' => 'YQ==', 'context' => 'dod']]]];
        yield 'get_attachment with a task id' => ['get_attachment', ['id' => 0, 'taskId' => 1]];
        yield 'get_attachment with new data' => ['get_attachment', ['id' => 0, 'data' => 'YQ==']];
    }

    private const array DOC = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello']]]]];

    /**
     * @param array<string, mixed> $arguments the placeholder id 0 is replaced by the task id
     */
    #[DataProvider('extraArguments')]
    public function testUnknownArgumentsAreRefusedAndNothingChanges(string $tool, array $arguments): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, TaskStatus::ToDo);
        if (\array_key_exists('id', $arguments)) {
            $arguments['id'] = $task->getId();
        }

        $message = $this->rpc($this->tokenOf($alice), 'tools/call', ['name' => $tool, 'arguments' => $arguments]);

        $this->assertRefused($message);
        $this->assertStoredState($task, 'Start me', TaskStatus::ToDo, []);
    }

    public function testCreateTaskRefusesExtraArgumentsAndCreatesNothing(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        [$team, $type] = $this->persistTeamWithType();
        $project = $this->persistProject();
        $before = $this->countTasksNamed($this->named('Forged'));

        $message = $this->rpc($this->tokenOf($alice), 'tools/call', [
            'name' => 'create_task',
            'arguments' => [
                'title' => $this->named('Forged'),
                'teamId' => $team->getId(),
                'typeId' => $type->getId(),
                'projectId' => $project->getId(),
                'dod' => self::DOC,
                'creator' => 9999,
                'assignees' => [$alice->getId()],
                'storyPoints' => 5,
                'status' => 'done',
            ],
        ]);

        $this->assertRefused($message);
        self::assertSame($before, $this->countTasksNamed($this->named('Forged')));
    }

    // ------------------------------------------------------------------ no bypass through /api

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function internalOperations(): iterable
    {
        yield 'edit the title' => ['PATCH', '/api/tasks/%d', '{"title":"Hacked"}'];
        yield 'delete the task' => ['DELETE', '/api/tasks/%d', ''];
        yield 'approve the task' => ['POST', '/api/tasks/%d/approval', ''];
        yield 'unblock the task' => ['POST', '/api/tasks/%d/unblock', '{}'];
        yield 'change the status' => ['PUT', '/api/tasks/%d/status', '{"status":"done"}'];
        yield 'add an attachment to the DoD' => ['POST', '/api/tasks/%d/attachments', '{"context":"dod"}'];
    }

    #[DataProvider('internalOperations')]
    public function testMcpTokenIsNotAcceptedByTheJsonApi(string $method, string $uri, string $body): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, TaskStatus::ToDo, blocked: true);

        $this->client->request(
            $method,
            sprintf($uri, $task->getId()),
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokenOf($alice),
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ],
            '' === $body ? null : $body,
        );

        self::assertResponseStatusCodeSame(401);
        self::assertSame(['error' => 'Authentication required.'], $this->responseJson());
        $this->assertStoredState($task, 'Start me', TaskStatus::ToDo, [], blocked: true);
    }

    // ------------------------------------------------------------------ helpers: MCP

    /**
     * Initializes a stateless-like session then sends one request; returns the response with id 2.
     *
     * @param array<string, mixed>|\stdClass $params
     *
     * @return array<string, mixed>
     */
    private function rpc(string $token, string $method, array|\stdClass $params): array
    {
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];

        $this->send($this->message(1, 'initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'kanbai-test', 'version' => '1.0.0'],
        ]), $headers);
        self::assertResponseIsSuccessful();

        $sessionId = $this->client->getResponse()->headers->get('Mcp-Session-Id');
        if (null !== $sessionId) {
            $headers['HTTP_MCP_SESSION_ID'] = $sessionId;
        }

        $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $headers);
        $this->send($this->message(2, $method, $params), $headers);

        foreach ($this->responseMessages() as $message) {
            if (($message['id'] ?? null) === 2) {
                return $message;
            }
        }

        self::fail('No JSON-RPC response with id 2.');
    }

    /**
     * @param array<string, mixed> $message
     */
    private function assertRefused(array $message): void
    {
        $refused = \array_key_exists('error', $message) || true === ($message['result']['isError'] ?? false);

        self::assertTrue($refused, 'The call must be refused: '.json_encode($message));
        self::assertArrayNotHasKey('structuredContent', $message['result'] ?? []);
    }

    /**
     * @param array<string, mixed>|\stdClass $params
     *
     * @return array<string, mixed>
     */
    private function message(int $id, string $method, array|\stdClass $params): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params];
    }

    /**
     * @param array<string, mixed>  $message
     * @param array<string, string> $server
     */
    private function send(array $message, array $server = []): void
    {
        $this->client->request(
            'POST',
            '/mcp',
            [],
            [],
            $server + [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json, text/event-stream',
            ],
            json_encode($message, \JSON_THROW_ON_ERROR),
        );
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

    // ------------------------------------------------------------------ helpers: fixtures

    private function named(string $base): string
    {
        return $base.' '.$this->suffix;
    }

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($this->suffix.'-'.$email, $name, self::PASSWORD);
    }

    private function tokenOf(Developer $developer): string
    {
        /** @var McpTokenManager $tokens */
        $tokens = static::getContainer()->get(McpTokenManager::class);

        return $tokens->reveal($developer);
    }

    /**
     * @return array{Team, TaskType} a new team with its type associated (1 approval)
     */
    private function persistTeamWithType(): array
    {
        $team = new Team($this->named('Core'));
        $type = new TaskType($this->named('Feature'));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(1);
        foreach ([$team, $type, $association] as $entity) {
            $this->entityManager()->persist($entity);
        }
        $this->entityManager()->flush();

        return [$team, $type];
    }

    private function persistProject(): Project
    {
        $project = new Project($this->named('Website'));
        $this->entityManager()->persist($project);
        $this->entityManager()->flush();

        return $project;
    }

    /**
     * A task "Start me" of $creator in a new team, with the given status, optionally assigned to
     * $creator and blocked.
     */
    private function persistTask(Developer $creator, TaskStatus $status, bool $blocked = false): Task
    {
        $team = new Team($this->named('Core'));
        $type = new TaskType($this->named('Feature'));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(1);
        $project = new Project($this->named('Website'));
        $task = new Task('Start me', $project, $team, $type, $creator);

        foreach ([$team, $type, $association, $project, $task] as $entity) {
            $this->entityManager()->persist($entity);
        }
        $this->entityManager()->flush();

        $task->moveToStatus($status);
        if ($blocked) {
            $task->block($creator, 'Waiting for the API');
        }
        $this->entityManager()->flush();

        return $task;
    }

    /**
     * @param list<int> $assigneeIds in assignment order
     */
    private function assertStoredState(Task $task, string $title, TaskStatus $status, array $assigneeIds, bool $blocked = false): void
    {
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Task::class, $task->getId());
        self::assertNotNull($stored);
        self::assertSame($title, $stored->getTitle());
        self::assertSame($status, $stored->getStatus());
        self::assertSame($assigneeIds, array_map(static fn (Developer $d): int => $d->getId(), $stored->getAssignees()));
        self::assertSame($blocked, $stored->isBlocked());
    }

    private function countTasksNamed(string $title): int
    {
        return (int) $this->entityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM task WHERE title = ?',
            [$title],
        );
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function responseJson(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);

        return $decoded;
    }
}
