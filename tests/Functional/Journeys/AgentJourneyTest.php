<?php

namespace App\Tests\Functional\Journeys;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\Team;
use App\Entity\TaskType;
use App\Service\Developer\AccountActivation;
use App\Service\Developer\McpTokenManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 074: end-to-end journeys of an agent, through the MCP endpoint only (POST /mcp, Bearer token).
 *
 * The agent is a developer with a personal MCP token. Humans act through the JSON API (session
 * login) to prepare the work: a task created and put into the active sprint of its team. The agent
 * then retrieves an available task, starts it, finishes it, and creates tasks; the restrictions of
 * the MCP access are checked along the way.
 *
 * TASK 119 (product rule to validate): start_task and finish_task follow the interface rule, no
 * status change for a task outside an active sprint (tool error, nothing changed).
 */
final class AgentJourneyTest extends WebTestCase
{
    use JourneyFixturesTrait;

    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ------------------------------------------------------------------ journeys

    public function testAnAgentRetrievesAnAvailableTaskOfTheActiveSprint(): void
    {
        [$team, $type] = $this->newTeamAndType('Retrieval', 0);
        $project = $this->newProject('Retrieval');
        $human = $this->developer('bob@example.com', 'Bob', $team);
        $agent = $this->developer('agent@example.com', 'Agent', $team);
        $taskId = $this->humanPreparesATaskInActiveSprint($human, $team, $type, $project);

        $listed = $this->listAvailableTasks($this->tokenOf($agent));

        self::assertSame([$taskId], array_column($listed['tasks'], 'id'));
        self::assertSame('todo', $listed['tasks'][0]['status']);
        self::assertFalse($listed['tasks'][0]['blocked']);
        self::assertSame([], $listed['tasks'][0]['assignees'] ?? []);
    }

    public function testAnAgentStartsAToDoTaskAndIsAssignedAutomatically(): void
    {
        [$team, $type] = $this->newTeamAndType('Start', 0);
        $project = $this->newProject('Start');
        $human = $this->developer('bob@example.com', 'Bob', $team);
        $agent = $this->developer('agent@example.com', 'Agent', $team);
        $taskId = $this->humanPreparesATaskInActiveSprint($human, $team, $type, $project);
        $token = $this->tokenOf($agent);

        $started = $this->callTool($token, 'start_task', ['id' => $taskId]);

        self::assertSame('in_progress', $started['status']);
        self::assertSame([$agent->getId()], array_column($started['assignees'], 'id'));

        // The human sees the same state through the JSON API.
        $this->client->loginUser($human);
        $this->client->jsonRequest('GET', '/api/tasks/'.$taskId);
        self::assertResponseIsSuccessful();
        self::assertSame('in_progress', $this->responseJson()['status']);
        self::assertSame([$agent->getId()], array_column($this->responseJson()['assignees'], 'id'));
    }

    public function testAnAgentFinishesItsTaskAndMovesItToDone(): void
    {
        [$team, $type] = $this->newTeamAndType('Finish', 0);
        $project = $this->newProject('Finish');
        $human = $this->developer('bob@example.com', 'Bob', $team);
        $agent = $this->developer('agent@example.com', 'Agent', $team);
        $taskId = $this->humanPreparesATaskInActiveSprint($human, $team, $type, $project);
        $token = $this->tokenOf($agent);
        $this->callTool($token, 'start_task', ['id' => $taskId]);

        $finished = $this->callTool($token, 'finish_task', ['id' => $taskId]);

        self::assertSame('done', $finished['status']);
        self::assertSame([$agent->getId()], array_column($finished['assignees'], 'id'));

        $this->client->loginUser($human);
        $this->client->jsonRequest('GET', '/api/tasks/'.$taskId);
        self::assertSame('done', $this->responseJson()['status']);
    }

    public function testAnAgentCreatesATaskWithADodInTheBacklog(): void
    {
        [$team, $type] = $this->newTeamAndType('Creation', 0);
        $project = $this->newProject('Creation');
        $agent = $this->developer('agent@example.com', 'Agent', $team);

        $created = $this->callTool($this->tokenOf($agent), 'create_task', [
            'title' => 'Write the migration guide',
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectId' => $project->getId(),
            'dod' => $this->doc('The guide is reviewed.'),
        ]);

        self::assertSame('Write the migration guide', $created['title']);
        self::assertSame('todo', $created['status']);
        self::assertSame($agent->getId(), $created['creator']['id']);
        self::assertSame([], $created['assignees']);

        $this->client->loginUser($agent);
        $this->client->jsonRequest('GET', '/api/tasks/'.$created['id']);
        self::assertResponseIsSuccessful();
        self::assertSame('Write the migration guide', $this->responseJson()['title']);
    }

    // ------------------------------------------------------------------ restrictions

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('taskCreationWithoutADod')]
    public function testAnAgentCannotCreateATaskWithoutADodAndNothingIsCreated(array $arguments): void
    {
        [$team, $type] = $this->newTeamAndType('No DoD', 0);
        $project = $this->newProject('No DoD');
        $agent = $this->developer('agent@example.com', 'Agent', $team);

        $message = $this->callToolMessage($this->tokenOf($agent), 'create_task', array_replace([
            'title' => 'Task without DoD',
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectId' => $project->getId(),
        ], $arguments));

        self::assertRefused($message);
        self::assertSame(0, $this->entityManager()->getRepository(Task::class)->count(['team' => $team]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function taskCreationWithoutADod(): iterable
    {
        yield 'no DoD' => [[]];
        yield 'null DoD' => [['dod' => null]];
        yield 'empty DoD' => [['dod' => ['type' => 'doc', 'content' => []]]];
    }

    /**
     * TASK 119 (product rule to validate): start_task applies the interface rule, a task outside an
     * active sprint (here: a backlog task created by a human) stays To do.
     */
    public function testAnAgentCannotStartABacklogTask(): void
    {
        [$team, $type] = $this->newTeamAndType('Backlog start', 0);
        $project = $this->newProject('Backlog start');
        $human = $this->developer('bob@example.com', 'Bob', $team);
        $agent = $this->developer('agent@example.com', 'Agent', $team);
        $taskId = $this->humanCreatesABacklogTask($human, $team, $type, $project);

        $message = $this->callToolMessage($this->tokenOf($agent), 'start_task', ['id' => $taskId]);

        self::assertRefused($message);
        $this->client->loginUser($human);
        $this->client->jsonRequest('GET', '/api/tasks/'.$taskId);
        self::assertSame('todo', $this->responseJson()['status']);
        self::assertSame([], $this->responseJson()['assignees']);

        // The interface refuses the same move.
        $this->client->jsonRequest('PUT', '/api/tasks/'.$taskId.'/status', ['status' => 'in_progress']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('status_transition_outside_active_sprint', $this->responseJson()['code'] ?? null);
    }

    /**
     * TASK 119: finish_task applies the same rule, an In progress task assigned to the agent but
     * outside an active sprint is not moved to Done.
     */
    public function testAnAgentCannotFinishATaskOutsideAnActiveSprint(): void
    {
        [$team, $type] = $this->newTeamAndType('Backlog finish', 0);
        $project = $this->newProject('Backlog finish');
        $human = $this->developer('bob@example.com', 'Bob', $team);
        $agent = $this->developer('agent@example.com', 'Agent', $team);
        $taskId = $this->humanCreatesABacklogTask($human, $team, $type, $project);
        // State left by an older rule (or written behind the use cases): In progress, assigned to the agent, no sprint.
        $connection = $this->entityManager()->getConnection();
        $connection->executeStatement("UPDATE task SET status = 'in_progress' WHERE id = ?", [$taskId]);
        $connection->executeStatement('INSERT INTO task_assignment (task_id, developer_id, assigned_at) VALUES (?, ?, NOW())', [$taskId, $agent->getId()]);
        $this->entityManager()->clear();

        $message = $this->callToolMessage($this->tokenOf($agent), 'finish_task', ['id' => $taskId]);

        self::assertRefused($message);
        $this->client->loginUser($human);
        $this->client->jsonRequest('GET', '/api/tasks/'.$taskId);
        self::assertSame('in_progress', $this->responseJson()['status']);
        self::assertSame([$agent->getId()], array_column($this->responseJson()['assignees'], 'id'));
    }

    /**
     * TASK 119, non-regression: once the human puts the same backlog task into an active sprint,
     * the agent starts and finishes it.
     */
    public function testAnAgentStartsAndFinishesABacklogTaskOnceItIsInTheActiveSprint(): void
    {
        [$team, $type] = $this->newTeamAndType('Backlog then sprint', 0);
        $project = $this->newProject('Backlog then sprint');
        $human = $this->developer('bob@example.com', 'Bob', $team);
        $agent = $this->developer('agent@example.com', 'Agent', $team);
        $taskId = $this->humanCreatesABacklogTask($human, $team, $type, $project);
        $token = $this->tokenOf($agent);
        self::assertRefused($this->callToolMessage($token, 'start_task', ['id' => $taskId]));

        $this->client->loginUser($human);
        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/sprints', [
            'tasks' => [['taskId' => $taskId, 'storyPoints' => null]],
            'confirmMissingStoryPoints' => true,
        ]);
        self::assertResponseStatusCodeSame(201);

        self::assertSame('in_progress', $this->callTool($token, 'start_task', ['id' => $taskId])['status']);
        self::assertSame('done', $this->callTool($token, 'finish_task', ['id' => $taskId])['status']);
    }

    public function testAnAgentCannotApproveATaskThroughMcp(): void
    {
        [$team, $type] = $this->newTeamAndType('Approval refused', 0);
        $project = $this->newProject('Approval refused');
        $human = $this->developer('bob@example.com', 'Bob', $team);
        $agent = $this->developer('agent@example.com', 'Agent', $team);
        $taskId = $this->humanPreparesATaskInActiveSprint($human, $team, $type, $project);

        $message = $this->callToolMessage($this->tokenOf($agent), 'approve_task', ['id' => $taskId]);

        self::assertRefused($message);
        $this->client->loginUser($human);
        $this->client->jsonRequest('GET', '/api/tasks/'.$taskId);
        self::assertSame(0, $this->responseJson()['approvalCount']);
    }

    public function testAnAgentOnlySeesTheAvailableTasksOfItsOwnTeams(): void
    {
        [$team, $type] = $this->newTeamAndType('Own team', 0);
        $project = $this->newProject('Own team');
        [$otherTeam, $otherType] = $this->newTeamAndType('Other team', 0);
        $otherProject = $this->newProject('Other team');
        $human = $this->developer('bob@example.com', 'Bob', $team, $otherTeam);
        $agent = $this->developer('agent@example.com', 'Agent', $team);
        $ownTaskId = $this->humanPreparesATaskInActiveSprint($human, $team, $type, $project, 'Mine');
        $this->humanPreparesATaskInActiveSprint($human, $otherTeam, $otherType, $otherProject, 'Theirs');

        $listed = $this->listAvailableTasks($this->tokenOf($agent));

        self::assertSame([$ownTaskId], array_column($listed['tasks'], 'id'));
    }

    public function testTheCallIsRefusedWithoutAnyToken(): void
    {
        $this->send($this->message(1, 'tools/list', []), []);

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheTokenOfADeactivatedDeveloperIsRefusedImmediately(): void
    {
        [$team, $type] = $this->newTeamAndType('Deactivation', 0);
        $project = $this->newProject('Deactivation');
        $human = $this->developer('bob@example.com', 'Bob', $team);
        $agent = $this->developer('agent@example.com', 'Agent', $team);
        $this->humanPreparesATaskInActiveSprint($human, $team, $type, $project);
        $token = $this->tokenOf($agent);
        $this->listAvailableTasks($token);

        /** @var AccountActivation $activation */
        $activation = static::getContainer()->get(AccountActivation::class);
        $activation->deactivate($this->entityManager()->find(Developer::class, $agent->getId()), $this->entityManager()->find(Developer::class, $human->getId()));
        $this->entityManager()->flush();

        $this->send($this->message(1, 'tools/list', []), ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheMcpTokenIsNotAcceptedByTheJsonApi(): void
    {
        [$team, $type] = $this->newTeamAndType('Api refused', 0);
        $project = $this->newProject('Api refused');
        $human = $this->developer('bob@example.com', 'Bob', $team);
        $agent = $this->developer('agent@example.com', 'Agent', $team);
        $taskId = $this->humanPreparesATaskInActiveSprint($human, $team, $type, $project);

        // The human's session is still open: drop it, so only the Bearer token is presented.
        $this->client->getCookieJar()->clear();
        $this->client->request('POST', '/api/tasks/'.$taskId.'/approval', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->tokenOf($agent)]);

        self::assertResponseStatusCodeSame(401);
    }

    // ------------------------------------------------------------------ helpers: the human side

    /**
     * A human creates a To do task through the API and puts it into the active sprint of the team
     * (sprint started with it through the API), so the agent can see it.
     */
    private function humanPreparesATaskInActiveSprint(Developer $human, Team $team, TaskType $type, Project $project, string $title = 'Ready for the agent'): int
    {
        $taskId = $this->humanCreatesABacklogTask($human, $team, $type, $project, $title);

        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/sprints', [
            'tasks' => [['taskId' => $taskId, 'storyPoints' => null]],
            'confirmMissingStoryPoints' => true,
        ]);
        self::assertResponseStatusCodeSame(201);

        return $taskId;
    }

    /**
     * A human creates a To do task through the API; it stays in the backlog (no sprint). The
     * human stays logged in.
     */
    private function humanCreatesABacklogTask(Developer $human, Team $team, TaskType $type, Project $project, string $title = 'Ready for the agent'): int
    {
        $this->client->loginUser($human);
        $this->client->jsonRequest('POST', '/api/tasks', [
            'title' => $title,
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectId' => $project->getId(),
            'dod' => $this->doc('Done when the agent finishes it.'),
        ]);
        self::assertResponseStatusCodeSame(201);

        return $this->responseJson()['id'];
    }

    // ------------------------------------------------------------------ helpers: MCP

    private function tokenOf(Developer $developer): string
    {
        /** @var McpTokenManager $tokens */
        $tokens = static::getContainer()->get(McpTokenManager::class);

        return $tokens->reveal($this->entityManager()->find(Developer::class, $developer->getId()));
    }

    /**
     * @return array<string, mixed> the structuredContent of list_available_tasks
     */
    private function listAvailableTasks(string $token): array
    {
        return $this->callTool($token, 'list_available_tasks', []);
    }

    /**
     * A successful tool call: its structuredContent.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function callTool(string $token, string $tool, array $arguments): array
    {
        $message = $this->callToolMessage($token, $tool, $arguments);

        self::assertArrayHasKey('result', $message, 'The tool call must succeed: '.json_encode($message));
        self::assertFalse($message['result']['isError'] ?? false, 'The tool must not report an error: '.json_encode($message));
        self::assertArrayHasKey('structuredContent', $message['result']);
        self::assertIsArray($message['result']['structuredContent']);

        return $message['result']['structuredContent'];
    }

    /**
     * @param array<string, mixed> $message
     */
    private function assertRefused(array $message): void
    {
        $refused = \array_key_exists('error', $message)
            || true === ($message['result']['isError'] ?? false);
        self::assertTrue($refused, 'The call must be refused: '.json_encode($message));
        self::assertArrayNotHasKey('structuredContent', $message['result'] ?? []);
    }

    /**
     * Handshake (initialize, initialized notification), then the single tools/call.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed> the JSON-RPC message answering the call (id 2)
     */
    private function callToolMessage(string $token, string $tool, array $arguments): array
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
            'name' => $tool,
            'arguments' => [] === $arguments ? new \stdClass() : $arguments,
        ]), $headers);

        foreach ($this->responseMessages() as $message) {
            if (2 === ($message['id'] ?? null)) {
                return $message;
            }
        }

        // A refusal at the transport level (e.g. 401) has no JSON-RPC answer: return it as an error.
        return ['error' => ['code' => $this->client->getResponse()->getStatusCode()]];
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
}
