<?php

namespace App\Tests\Functional\Mcp;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Mcp\CommentAdditionTool;
use App\Mcp\TaskCreationTool;
use App\Mcp\TaskFinishTool;
use App\Mcp\TaskStartTool;
use App\Service\Comment\Comments;
use App\Service\Comment\McpCommentAddition;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use App\Service\Task\McpTaskCreation;
use App\Service\Task\McpTaskFinish;
use App\Service\Task\McpTaskStart;
use App\Service\Task\TaskCreation;
use App\Service\Task\TaskStatusTransition;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 072: the business rules live in the backend services, shared by the JSON API and the MCP.
 *
 * - Architecture: the MCP tools (App\Mcp) depend on application services only, never on a
 *   Doctrine repository, the EntityManager or a DBAL connection.
 * - Shared services: each MCP operation and its API counterpart are built on the same service
 *   (status transitions, task creation, comments).
 * - Parity: the same rule refuses the same operation in both interfaces, with nothing changed:
 *   a blocked task cannot move, and To do -> Done is refused.
 *
 * The API side is called with a session (POST /api/login), the MCP side with the personal MCP token.
 */
final class SharedBusinessRulesTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ------------------------------------------------------------------ architecture

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function mcpToolClasses(): iterable
    {
        yield 'prepare_task_creation' => [\App\Mcp\TaskCreationPreparationTool::class];
        yield 'get_task' => [\App\Mcp\TaskRetrievalTool::class];
        yield 'list_available_tasks' => [\App\Mcp\AvailableTaskListTool::class];
        yield 'create_task' => [TaskCreationTool::class];
        yield 'start_task' => [TaskStartTool::class];
        yield 'finish_task' => [TaskFinishTool::class];
        yield 'add_comment' => [CommentAdditionTool::class];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('mcpToolClasses')]
    public function testMcpToolsDependOnApplicationServicesOnly(string $class): void
    {
        $constructor = new \ReflectionClass($class)->getConstructor();
        self::assertNotNull($constructor);

        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            self::assertInstanceOf(\ReflectionNamedType::class, $type);
            $name = $type->getName();

            self::assertDoesNotMatchRegularExpression('/Repository$/', $name, $class.' must not use a repository.');
            self::assertNotSame(EntityManagerInterface::class, $name, $class.' must not use the EntityManager.');
            self::assertNotSame(\Doctrine\DBAL\Connection::class, $name, $class.' must not use a DBAL connection.');
        }
    }

    public function testMcpOperationsAndTheApiShareTheStatusTransitionService(): void
    {
        foreach ([McpTaskStart::class, McpTaskFinish::class] as $class) {
            self::assertContains(
                TaskStatusTransition::class,
                $this->constructorTypes($class),
                $class.' must apply the shared status transition rules.',
            );
        }

        self::assertContains(
            TaskStatusTransition::class,
            $this->constructorTypes(\App\Controller\Api\TaskStatusController::class),
            'The status endpoint of the API must use the same service.',
        );
    }

    public function testMcpCreationAndTheApiShareTheTaskCreationService(): void
    {
        self::assertContains(TaskCreation::class, $this->constructorTypes(McpTaskCreation::class));
        self::assertContains(TaskCreation::class, $this->constructorTypes(\App\Controller\Api\TaskController::class));
    }

    public function testMcpCommentsAndTheApiShareTheCommentService(): void
    {
        self::assertContains(Comments::class, $this->constructorTypes(McpCommentAddition::class));
        self::assertContains(Comments::class, $this->constructorTypes(\App\Controller\Api\CommentController::class));
    }

    // ------------------------------------------------------------------ parity of refusals

    public function testABlockedTaskRefusesTheSameMoveInBothInterfaces(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, TaskStatus::ToDo, blocked: true);

        $message = $this->rpc($this->tokenOf($bob), 'start_task', ['id' => $task->getId()]);
        $this->assertMcpRefused($message);

        $this->loginAs('bob@example.com');
        $this->client->jsonRequest('PUT', '/api/tasks/'.$task->getId().'/status', ['status' => 'in_progress']);
        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());

        $this->assertStored($task, TaskStatus::ToDo, [], blocked: true);
    }

    public function testToDoToDoneIsRefusedInBothInterfaces(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, TaskStatus::ToDo, assignees: [$bob]);

        $message = $this->rpc($this->tokenOf($bob), 'finish_task', ['id' => $task->getId()]);
        $this->assertMcpRefused($message);

        $this->loginAs('bob@example.com');
        $this->client->jsonRequest('PUT', '/api/tasks/'.$task->getId().'/status', ['status' => 'done']);
        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());

        $this->assertStored($task, TaskStatus::ToDo, [$bob->getId()], blocked: false);
    }

    // ------------------------------------------------------------------ helpers: MCP

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function rpc(string $token, string $tool, array $arguments): array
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
        $this->send($this->message(2, 'tools/call', ['name' => $tool, 'arguments' => $arguments]), $headers);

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
    private function assertMcpRefused(array $message): void
    {
        $refused = \array_key_exists('error', $message) || true === ($message['result']['isError'] ?? false);

        self::assertTrue($refused, 'The MCP call must be refused: '.json_encode($message));
        self::assertArrayNotHasKey('structuredContent', $message['result'] ?? []);
    }

    /**
     * @return array<string, mixed>
     */
    private function message(int $id, string $method, array|\stdClass $params): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params];
    }

    /**
     * @param array<string, mixed> $message
     */
    private function send(array $message, array $headers = []): void
    {
        $this->client->request(
            'POST',
            '/mcp',
            [],
            [],
            $headers + [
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

    // ------------------------------------------------------------------ helpers: API and fixtures

    private function loginAs(string $email): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->jsonRequest('POST', '/api/login', ['email' => $this->suffix.'-'.$email, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * @return list<string>
     */
    private function constructorTypes(string $class): array
    {
        $constructor = new \ReflectionClass($class)->getConstructor();
        self::assertNotNull($constructor, $class.' has no constructor.');

        return array_map(
            static fn (\ReflectionParameter $p): string => (string) $p->getType(),
            $constructor->getParameters(),
        );
    }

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
     * @param list<Developer> $assignees in assignment order
     */
    private function persistTask(Developer $creator, TaskStatus $status, array $assignees = [], bool $blocked = false): Task
    {
        $team = new Team($this->named('Core'));
        $type = new TaskType($this->named('Feature'));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(1);
        $project = new Project($this->named('Website'));
        $task = new Task($this->named('Shared rules'), $project, $team, $type, $creator);

        foreach ([$team, $type, $association, $project, $task] as $entity) {
            $this->entityManager()->persist($entity);
        }
        $this->entityManager()->flush();

        $task->moveToStatus($status);
        foreach ($assignees as $assignee) {
            $task->assign($assignee);
        }
        if ($blocked) {
            $task->block($creator, 'Waiting for the API');
        }
        $this->entityManager()->flush();

        return $task;
    }

    /**
     * @param list<int> $assigneeIds in assignment order
     */
    private function assertStored(Task $task, TaskStatus $status, array $assigneeIds, bool $blocked): void
    {
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Task::class, $task->getId());
        self::assertNotNull($stored);
        self::assertSame($status, $stored->getStatus());
        self::assertSame($assigneeIds, array_map(static fn (Developer $d): int => $d->getId(), $stored->getAssignees()));
        self::assertSame($blocked, $stored->isBlocked());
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
