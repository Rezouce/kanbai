<?php

namespace App\Tests\Functional\Mcp;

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
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 066: moving a task from In progress to Done through the MCP tool "finish_task".
 *
 * Called like a real agent: JSON-RPC "tools/call" on POST /mcp, with the personal MCP token of the
 * developer as Bearer token. Tool name "finish_task", arguments:
 *   {"id": int (required)}
 *
 * structuredContent on success: the task JSON of the API (the keys of TaskViewFactory::create():
 * id, title, description, dod, project, team, type, storyPoints, status, backlogPosition, blocked,
 * readyForWork, approvalCount, requiredApprovals, creator, assignees, createdAt, updatedAt), with
 * the status ("done") and the assignees after the change. Assignees: [{"id", "name", "avatar"}].
 *
 * Rules (the status transition rules of the interface, TaskStatusTransition, plus the MCP rules):
 * - Only an In progress task moves, to Done. Any other status (To do, Done) is refused, nothing changes.
 * - The task must already be assigned to the developer of the token; other assignees may remain. An
 *   unassigned task is refused and is NOT assigned (no auto-assignment on this tool).
 * - A blocked task cannot be moved (BlockedTaskStatusChangeException) and stays blocked.
 * - A Done task (of an active or closed sprint, or outside any sprint) is never reopened or modified
 *   by this tool: it is not In progress, so it is refused.
 * - No approval is required to move to Done (the interface does not require any).
 * - An unknown or archived task is not found: tool error (isError = true) with the text "Task not found.".
 * - A refusal is either a JSON-RPC error (invalid parameters) or a tool error (result.isError = true,
 *   the reason as text): both are accepted here. Nothing is changed in either case.
 * - Without a token the call is refused (401) before any tool runs.
 */
final class TaskFinishToolTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';
    private const string TOOL = 'finish_task';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ------------------------------------------------------------------ success

    public function testMovesAnInProgressTaskAssignedToTheDeveloperToDone(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, TaskStatus::InProgress, assignees: [$alice]);

        $finished = $this->finishTask($this->tokenOf($alice), $task->getId());

        self::assertSame($task->getId(), $finished['id']);
        self::assertSame('done', $finished['status']);
        self::assertSame([['id' => $alice->getId(), 'name' => 'Alice', 'avatar' => null]], $finished['assignees']);

        $this->assertStoredState($task, TaskStatus::Done, [$alice->getId()], blocked: false);
    }

    public function testTheResultIsReturnedWithTheUpdatedStatus(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, TaskStatus::InProgress, assignees: [$alice]);

        $finished = $this->finishTask($this->tokenOf($alice), $task->getId());

        self::assertArrayHasKey('status', $finished);
        self::assertArrayHasKey('assignees', $finished);
        self::assertSame('done', $finished['status']);
        self::assertSame($task->getTitle(), $finished['title']);
        self::assertSame([$alice->getId()], $this->assigneeIds($finished));
    }

    public function testTheDeveloperAmongSeveralAssigneesCanFinishAndTheAssigneesAreKept(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, TaskStatus::InProgress, assignees: [$carol, $alice, $bob]);

        $finished = $this->finishTask($this->tokenOf($alice), $task->getId());

        self::assertSame('done', $finished['status']);
        self::assertSame([$carol->getId(), $alice->getId(), $bob->getId()], $this->assigneeIds($finished));

        $this->assertStoredState($task, TaskStatus::Done, [$carol->getId(), $alice->getId(), $bob->getId()], blocked: false);
    }

    public function testAnInProgressTaskOfAnActiveSprintIsMovedToDone(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, TaskStatus::InProgress, assignees: [$alice], sprint: 'active');

        $finished = $this->finishTask($this->tokenOf($alice), $task->getId());

        self::assertSame('done', $finished['status']);
        $this->assertStoredState($task, TaskStatus::Done, [$alice->getId()], blocked: false);
    }

    public function testAnInProgressTaskOutsideAnySprintIsMovedToDoneLikeInTheInterface(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, TaskStatus::InProgress, assignees: [$alice]);

        $finished = $this->finishTask($this->tokenOf($alice), $task->getId());

        self::assertSame('done', $finished['status']);
        $this->assertStoredState($task, TaskStatus::Done, [$alice->getId()], blocked: false);
    }

    // ------------------------------------------------------------------ refusals on assignment

    public function testAnInProgressTaskAssignedOnlyToAnotherDeveloperIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, TaskStatus::InProgress, assignees: [$bob]);

        $this->assertRefused($this->tokenOf($alice), $task->getId());

        $this->assertStoredState($task, TaskStatus::InProgress, [$bob->getId()], blocked: false);
    }

    public function testAnInProgressTaskAssignedToSeveralOthersIsRefusedForADeveloperNotAssigned(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, TaskStatus::InProgress, assignees: [$bob, $carol]);

        $this->assertRefused($this->tokenOf($alice), $task->getId());

        $this->assertStoredState($task, TaskStatus::InProgress, [$bob->getId(), $carol->getId()], blocked: false);
    }

    public function testAnUnassignedInProgressTaskIsRefusedAndTheDeveloperIsNotAssigned(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, TaskStatus::InProgress);

        $this->assertRefused($this->tokenOf($alice), $task->getId());

        $this->assertStoredState($task, TaskStatus::InProgress, [], blocked: false);
    }

    // ------------------------------------------------------------------ refusals on the transition

    public function testABlockedTaskCannotBeMoved(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, TaskStatus::InProgress, assignees: [$alice], blocked: true);

        $this->assertRefused($this->tokenOf($alice), $task->getId());

        $this->assertStoredState($task, TaskStatus::InProgress, [$alice->getId()], blocked: true);
    }

    /**
     * Only an In progress task moves to Done: a To do task (To do -> Done is not an allowed
     * transition) and a Done task (of an active sprint, of a closed sprint, or outside any sprint:
     * never reopened or modified through this tool) are refused.
     *
     * @return iterable<string, array{TaskStatus, string|null}>
     */
    public static function nonInProgressStatuses(): iterable
    {
        yield 'to do' => [TaskStatus::ToDo, null];
        yield 'done in an active sprint' => [TaskStatus::Done, 'active'];
        yield 'done in a closed sprint' => [TaskStatus::Done, 'closed'];
        yield 'done outside any sprint' => [TaskStatus::Done, null];
    }

    #[DataProvider('nonInProgressStatuses')]
    public function testOnlyAnInProgressTaskMovesToDone(TaskStatus $from, ?string $sprint): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, $from, assignees: [$alice], sprint: $sprint);

        $this->assertRefused($this->tokenOf($alice), $task->getId());

        $this->assertStoredState($task, $from, [$alice->getId()], blocked: false);
    }

    // ------------------------------------------------------------------ outside an active sprint (TASK 119)

    /**
     * TASK 119 (product rule to validate): an In progress task assigned to the developer of the
     * token but outside an active sprint (backlog, or only closed sprints) is not moved to Done,
     * as in the interface: refused, nothing changes.
     *
     * @return iterable<string, array{string|null}>
     */
    public static function outsideAnActiveSprint(): iterable
    {
        yield 'outside any sprint' => [null];
        yield 'in a closed sprint' => ['closed'];
    }

    #[DataProvider('outsideAnActiveSprint')]
    public function testAnInProgressTaskOutsideAnActiveSprintIsRefusedLikeInTheInterface(?string $sprint): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, TaskStatus::InProgress, assignees: [$alice], sprint: $sprint);

        $this->assertRefused($this->tokenOf($alice), $task->getId());

        $this->assertStoredState($task, TaskStatus::InProgress, [$alice->getId()], blocked: false);
    }

    // ------------------------------------------------------------------ unknown or archived tasks

    public function testAnUnknownTaskIsNotFound(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');

        $message = $this->callTool($this->tokenOf($alice), ['id' => 2_147_483_000]);

        self::assertTrue($message['result']['isError'] ?? false, 'The tool must report an error.');
        self::assertSame('Task not found.', $message['result']['content'][0]['text'] ?? null);
        self::assertArrayNotHasKey('structuredContent', $message['result']);
    }

    public function testAnArchivedTaskIsNotFoundAndNotMoved(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, TaskStatus::InProgress, assignees: [$alice], archived: true);

        $message = $this->callTool($this->tokenOf($alice), ['id' => $task->getId()]);

        self::assertTrue($message['result']['isError'] ?? false, 'The tool must report an error.');
        self::assertSame('Task not found.', $message['result']['content'][0]['text'] ?? null);
        self::assertArrayNotHasKey('structuredContent', $message['result']);

        $this->assertStoredState($task, TaskStatus::InProgress, [$alice->getId()], blocked: false);
    }

    // ------------------------------------------------------------------ arguments and authentication

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidArguments(): iterable
    {
        yield 'id missing' => [[]];
        yield 'id not an integer' => [['id' => 'abc']];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidArguments')]
    public function testInvalidArgumentsAreRefused(array $arguments): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, TaskStatus::InProgress, assignees: [$alice]);

        $message = $this->callTool($this->tokenOf($alice), $arguments);

        $refused = \array_key_exists('error', $message)
            || true === ($message['result']['isError'] ?? false);
        self::assertTrue($refused, 'The call must be refused: '.json_encode($message));
        self::assertArrayNotHasKey('structuredContent', $message['result'] ?? []);

        $this->assertStoredState($task, TaskStatus::InProgress, [$alice->getId()], blocked: false);
    }

    public function testCallWithoutTokenIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, TaskStatus::InProgress, assignees: [$alice]);

        $this->send($this->message(1, 'initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'kanbai-test', 'version' => '1.0.0'],
        ]));

        self::assertResponseStatusCodeSame(401);

        $this->assertStoredState($task, TaskStatus::InProgress, [$alice->getId()], blocked: false);
    }

    // ------------------------------------------------------------------ helpers: calls

    /**
     * Finishes the task and asserts the success of the call; returns the structuredContent.
     *
     * @return array<string, mixed>
     */
    private function finishTask(string $token, int $id): array
    {
        $message = $this->callTool($token, ['id' => $id]);

        self::assertArrayHasKey('result', $message, 'The tool call must succeed.');
        self::assertFalse($message['result']['isError'] ?? false, 'The tool must not report an error: '.json_encode($message));
        self::assertArrayHasKey('structuredContent', $message['result']);
        self::assertIsArray($message['result']['structuredContent']);

        return $message['result']['structuredContent'];
    }

    /**
     * A refusal is a JSON-RPC error or a tool error; in both cases nothing is changed.
     */
    private function assertRefused(string $token, int $id): void
    {
        $message = $this->callTool($token, ['id' => $id]);

        $refused = \array_key_exists('error', $message)
            || true === ($message['result']['isError'] ?? false);
        self::assertTrue($refused, 'The call must be refused: '.json_encode($message));
        self::assertArrayNotHasKey('structuredContent', $message['result'] ?? []);
    }

    /**
     * @param list<int> $assigneeIds in assignment order
     */
    private function assertStoredState(Task $task, TaskStatus $status, array $assigneeIds, bool $blocked): void
    {
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Task::class, $task->getId());
        self::assertNotNull($stored, 'The task must still exist.');
        self::assertSame($status, $stored->getStatus(), 'The status must be unchanged.');
        self::assertSame($blocked, $stored->isBlocked(), 'The blocked flag must be unchanged.');
        self::assertSame($assigneeIds, array_map(static fn (Developer $d): int => (int) $d->getId(), $stored->getAssignees()), 'The assignees must be unchanged.');
    }

    /**
     * @param array<string, mixed> $structured
     *
     * @return list<int>
     */
    private function assigneeIds(array $structured): array
    {
        return array_map(static fn (array $assignee): int => $assignee['id'], $structured['assignees']);
    }

    /**
     * Handshake (initialize, initialized notification), then the single tools/call.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed> the JSON-RPC message answering the call (id 2)
     */
    private function callTool(string $token, array $arguments): array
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

        $this->send($this->message(2, 'tools/call', [
            'name' => self::TOOL,
            'arguments' => [] === $arguments ? new \stdClass() : $arguments,
        ]), $headers);

        foreach ($this->responseMessages() as $message) {
            if (($message['id'] ?? null) === 2) {
                return $message;
            }
        }

        self::fail('No JSON-RPC response with id 2.');
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function message(int $id, string $method, array $params): array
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
     * A task in a new team (type associated with it, 1 approval required, no approval given),
     * project, of $creator, with the given status, assignees (in that order), blocked and/or
     * archived, and planned in a sprint: $sprint is 'active', 'closed' or null (no sprint).
     *
     * @param list<Developer> $assignees
     */
    private function persistTask(Developer $creator, TaskStatus $status, array $assignees = [], bool $blocked = false, bool $archived = false, ?string $sprint = null): Task
    {
        $team = new Team($this->named('Core'));
        $type = new TaskType($this->named('Feature'));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(1);
        $project = new Project($this->named('Website'));
        $task = new Task($this->named('Finish me'), $project, $team, $type, $creator);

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
        if ($archived) {
            $task->archive();
        }
        $this->entityManager()->flush();

        if (null !== $sprint) {
            $occurrenceSprint = new Sprint($team, 1, $this->named('Sprint'));
            if ('closed' === $sprint) {
                $occurrenceSprint->close();
            }
            $this->entityManager()->persist($occurrenceSprint);
            $this->entityManager()->flush();
            $this->entityManager()->persist(SprintOccurrence::planned($occurrenceSprint, $task, 5.0));
            $this->entityManager()->flush();
        }

        return $task;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
