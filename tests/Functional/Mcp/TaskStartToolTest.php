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
 * TASK 065: moving a task from To do to In progress through the MCP tool "start_task".
 *
 * Called like a real agent: JSON-RPC "tools/call" on POST /mcp, with the personal MCP token of the
 * developer as Bearer token. Tool name "start_task", arguments:
 *   {"id": int (required)}
 *
 * structuredContent on success: the task JSON of the API (the keys of TaskViewFactory::create():
 * id, title, description, dod, project, team, type, storyPoints, status, backlogPosition, blocked,
 * readyForWork, approvalCount, requiredApprovals, creator, assignees, createdAt, updatedAt), with
 * the status and the assignees after the change. Assignees: [{"id", "name", "avatar"}] in
 * assignment order.
 *
 * Rules (the status transition rules of the interface, TaskStatusTransition, plus the MCP rules):
 * - Only a To do task moves, to In progress. Any other status is refused, nothing changes.
 * - The task must be unassigned or already assigned to the developer of the token. A task assigned
 *   to other developers only (or to others, the developer of the token excluded) is refused.
 * - When unassigned, the developer of the token becomes its assignee (appended, through TaskAssignments).
 * - A blocked task cannot be moved (BlockedTaskStatusChangeException), and stays blocked.
 * - TASK 119: the task must take part in an active sprint, as in the interface; a backlog task
 *   (or a task of a closed sprint only) stays To do, nobody is assigned.
 * - An unknown or archived task is not found: tool error (isError = true) with the text "Task not found.".
 * - A refusal is either a JSON-RPC error (invalid parameters) or a tool error (result.isError = true,
 *   the reason as text): both are accepted here. Nothing is changed in either case.
 * - Without a token the call is refused (401) before any tool runs.
 */
final class TaskStartToolTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';
    private const string TOOL = 'start_task';

    private KernelBrowser $client;
    private string $suffix;
    /** @var list<Developer> every developer registered by the test, default members of the team of the task */
    private array $registered = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ------------------------------------------------------------------ success

    public function testMovesAUnassignedToDoTaskToInProgressAndAssignsTheDeveloperOfTheToken(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo);

        $started = $this->startTask($this->tokenOf($alice), $task->getId());

        self::assertSame($task->getId(), $started['id']);
        self::assertSame('in_progress', $started['status']);
        self::assertSame([['id' => $alice->getId(), 'name' => 'Alice', 'avatar' => null]], $started['assignees']);

        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Task::class, $task->getId());
        self::assertNotNull($stored);
        self::assertSame(TaskStatus::InProgress, $stored->getStatus());
        self::assertSame([$alice->getId()], array_map(static fn (Developer $d): int => $d->getId(), $stored->getAssignees()));
    }

    public function testTheAssignedIsTheDeveloperOfTheTokenNotAnotherOne(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo);

        $started = $this->startTask($this->tokenOf($bob), $task->getId());

        self::assertSame('in_progress', $started['status']);
        self::assertSame([['id' => $bob->getId(), 'name' => 'Bob', 'avatar' => null]], $started['assignees']);
    }

    public function testATaskAlreadyAssignedToTheDeveloperKeepsItsAssignees(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo, assignees: [$alice]);

        $started = $this->startTask($this->tokenOf($alice), $task->getId());

        self::assertSame('in_progress', $started['status']);
        self::assertSame([$alice->getId()], $this->assigneeIds($started));
        self::assertNotContains($bob->getId(), $this->assigneeIds($started));
    }

    public function testTheDeveloperAlreadyAssignedAmongOthersIsKeptWithoutChangingTheOrder(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo, assignees: [$carol, $bob]);

        $started = $this->startTask($this->tokenOf($bob), $task->getId());

        self::assertSame('in_progress', $started['status']);
        self::assertSame([$carol->getId(), $bob->getId()], $this->assigneeIds($started));
    }

    public function testTheResultIsStoredAndReturnedWithTheUpdatedStatusAndAssignees(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo);

        $started = $this->startTask($this->tokenOf($alice), $task->getId());

        self::assertArrayHasKey('status', $started);
        self::assertArrayHasKey('assignees', $started);
        self::assertSame('in_progress', $started['status']);
        self::assertSame([$alice->getId()], $this->assigneeIds($started));
        self::assertSame($task->getTitle(), $started['title']);
    }

    // ------------------------------------------------------------------ refusals on assignment

    public function testATaskAssignedExclusivelyToAnotherDeveloperIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo, assignees: [$bob]);

        $this->assertRefused($this->tokenOf($alice), $task->getId());

        $this->assertStoredState($task, TaskStatus::ToDo, [$bob->getId()], blocked: false);
    }

    public function testATaskAssignedToSeveralOthersIsRefusedForADeveloperNotAssigned(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo, assignees: [$bob, $carol]);

        $this->assertRefused($this->tokenOf($alice), $task->getId());

        $this->assertStoredState($task, TaskStatus::ToDo, [$bob->getId(), $carol->getId()], blocked: false);
    }

    // ------------------------------------------------------------------ refusals on the team (TASK 179)

    /**
     * TASK 179 (product rule to validate, Kanbai.md §15): only a task of one of the developer's
     * teams is started, consistent with list_available_tasks. The refusal has the message of an
     * unknown team or a team the developer is not a member of in create_task (TASK 172).
     */
    public function testAnUnassignedTaskOfATeamTheDeveloperIsNotAMemberOfIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo, members: [$alice]);

        $message = $this->callTool($this->tokenOf($bob), ['id' => $task->getId()]);

        self::assertTrue($message['result']['isError'] ?? false, 'The tool must report an error: '.json_encode($message));
        self::assertSame(
            \sprintf('Team %d is not one of your teams.', $task->getTeam()->getId()),
            $message['result']['content'][0]['text'] ?? null,
        );
        self::assertArrayNotHasKey('structuredContent', $message['result']);
        $this->assertStoredState($task, TaskStatus::ToDo, [], blocked: false);
    }

    public function testATaskAssignedToTheDeveloperInATeamHeIsNotAMemberOfIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo, assignees: [$bob], members: [$alice]);

        $message = $this->callTool($this->tokenOf($bob), ['id' => $task->getId()]);

        self::assertTrue($message['result']['isError'] ?? false, 'The tool must report an error: '.json_encode($message));
        self::assertSame(
            \sprintf('Team %d is not one of your teams.', $task->getTeam()->getId()),
            $message['result']['content'][0]['text'] ?? null,
        );
        $this->assertStoredState($task, TaskStatus::ToDo, [$bob->getId()], blocked: false);
    }

    public function testATaskOfATeamWithoutMemberIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo, members: []);

        $this->assertRefused($this->tokenOf($alice), $task->getId());

        $this->assertStoredState($task, TaskStatus::ToDo, [], blocked: false);
    }

    public function testAMemberRemovedFromTheTeamCannotStartItsTasksAnyMore(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo, members: [$alice, $bob]);
        $token = $this->tokenOf($bob);

        $team = $this->entityManager()->find(Team::class, $task->getTeam()->getId());
        $member = $this->entityManager()->find(Developer::class, $bob->getId());
        self::assertNotNull($team);
        self::assertNotNull($member);
        $team->removeMember($member);
        $this->entityManager()->flush();

        $this->assertRefused($token, $task->getId());

        $this->assertStoredState($task, TaskStatus::ToDo, [], blocked: false);
    }

    // ------------------------------------------------------------------ refusals on the transition

    public function testABlockedTaskCannotBeMoved(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo, blocked: true);

        $this->assertRefused($this->tokenOf($alice), $task->getId());

        $this->assertStoredState($task, TaskStatus::ToDo, [], blocked: true);
    }

    public function testABlockedTaskAssignedToTheDeveloperCannotBeMoved(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo, assignees: [$alice], blocked: true);

        $this->assertRefused($this->tokenOf($alice), $task->getId());

        $this->assertStoredState($task, TaskStatus::ToDo, [$alice->getId()], blocked: true);
    }

    /**
     * @return iterable<string, array{TaskStatus}>
     */
    public static function nonToDoStatuses(): iterable
    {
        yield 'in progress' => [TaskStatus::InProgress];
        yield 'done' => [TaskStatus::Done];
    }

    #[DataProvider('nonToDoStatuses')]
    public function testOnlyAToDoTaskMoves(TaskStatus $from): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($this->named('Core'), $alice, $from, assignees: [$alice]);

        $this->assertRefused($this->tokenOf($alice), $task->getId());

        $this->assertStoredState($task, $from, [$alice->getId()], blocked: false);
    }

    // ------------------------------------------------------------------ outside an active sprint (TASK 119)

    /**
     * TASK 119 (product rule to validate): a To do task outside an active sprint (backlog, or
     * only closed sprints) cannot be started, as in the interface: refused, nothing changes (the
     * developer of the token is not assigned).
     *
     * @return iterable<string, array{string|null}>
     */
    public static function outsideAnActiveSprint(): iterable
    {
        yield 'backlog task' => [null];
        yield 'task of a closed sprint' => ['closed'];
    }

    #[DataProvider('outsideAnActiveSprint')]
    public function testAToDoTaskOutsideAnActiveSprintCannotBeStarted(?string $sprint): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo, sprint: $sprint);

        $this->assertRefused($this->tokenOf($alice), $task->getId());

        $this->assertStoredState($task, TaskStatus::ToDo, [], blocked: false);
    }

    public function testAToDoTaskOfTheActiveSprintIsStarted(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo, sprint: 'active');

        $started = $this->startTask($this->tokenOf($alice), $task->getId());

        self::assertSame('in_progress', $started['status']);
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
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo, archived: true);

        $message = $this->callTool($this->tokenOf($alice), ['id' => $task->getId()]);

        self::assertTrue($message['result']['isError'] ?? false, 'The tool must report an error.');
        self::assertSame('Task not found.', $message['result']['content'][0]['text'] ?? null);
        self::assertArrayNotHasKey('structuredContent', $message['result']);

        $this->assertStoredState($task, TaskStatus::ToDo, [], blocked: false);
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
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo);

        $message = $this->callTool($this->tokenOf($alice), $arguments);

        $refused = \array_key_exists('error', $message)
            || true === ($message['result']['isError'] ?? false);
        self::assertTrue($refused, 'The call must be refused: '.json_encode($message));
        self::assertArrayNotHasKey('structuredContent', $message['result'] ?? []);

        $this->assertStoredState($task, TaskStatus::ToDo, [], blocked: false);
    }

    public function testCallWithoutTokenIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($this->named('Core'), $alice, TaskStatus::ToDo);

        $this->send($this->message(1, 'initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'kanbai-test', 'version' => '1.0.0'],
        ]));

        self::assertResponseStatusCodeSame(401);

        $this->assertStoredState($task, TaskStatus::ToDo, [], blocked: false);
    }

    // ------------------------------------------------------------------ helpers: calls

    /**
     * Starts the task and asserts the success of the call; returns the structuredContent.
     *
     * @return array<string, mixed>
     */
    private function startTask(string $token, int $id): array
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

        return $this->registered[] = $registration->register($this->suffix.'-'.$email, $name, self::PASSWORD);
    }

    private function tokenOf(Developer $developer): string
    {
        /** @var McpTokenManager $tokens */
        $tokens = static::getContainer()->get(McpTokenManager::class);

        return $tokens->reveal($developer);
    }

    /**
     * A task in a new team (type associated with it, 1 approval), project, of $creator, with the
     * given status, assignees (in that order), blocked and/or archived, planned in a sprint:
     * $sprint is 'active' (default: TASK 119, only a task of an active sprint changes status),
     * 'closed' or null (backlog, no sprint). The members of the team are $members, every developer
     * registered so far by default (TASK 179: only a member of the team starts a task).
     *
     * @param list<Developer>      $assignees
     * @param list<Developer>|null $members
     */
    private function persistTask(string $teamName, Developer $creator, TaskStatus $status, array $assignees = [], bool $blocked = false, bool $archived = false, ?string $sprint = 'active', ?array $members = null): Task
    {
        $team = new Team($teamName);
        foreach ($members ?? $this->registered as $member) {
            $team->addMember($member);
        }
        $type = new TaskType($this->named('Feature'));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(1);
        $project = new Project($this->named('Website'));
        $task = new Task($this->named('Start me'), $project, $team, $type, $creator);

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
            $this->entityManager()->persist(SprintOccurrence::planned($occurrenceSprint, $task, 3.0));
            $this->entityManager()->flush();
        }

        return $task;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
