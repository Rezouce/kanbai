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
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 063: list of the tasks available for an agent, through the MCP tool "list_available_tasks".
 *
 * Called like a real agent: JSON-RPC "tools/call" on POST /mcp, with the personal MCP token of the
 * developer as Bearer token. Tool name "list_available_tasks", no argument.
 *
 * structuredContent (keys used by these tests): {"tasks": [task, ...]} where each task carries at
 * least:
 *   {"id", "title", "project": {"id", "name"}, "team": {"id", "name"}, "type": {"id", "name"},
 *    "storyPoints", "status", "backlogPosition", "blocked", "readyForWork", "approvalCount",
 *    "requiredApprovals"}
 *
 * A task is listed only when ALL of the following hold:
 * - its status is To do;
 * - it has no assignee;
 * - it is not blocked;
 * - it is in the active sprint of its team (no planned/added occurrence in a closed sprint or in
 *   the backlog only);
 * - its team is a team of the authenticated developer (membership), archived or not (TASK 200: the
 *   active sprint of an archived team stays alive until it is closed, TASK 184);
 * - it is not archived (archived tasks are out of the operational MCP scope, see TASK 062).
 *
 * Decisions taken where the spec is silent:
 * - archived tasks are excluded, as they are for get_task; the tasks of the active sprint of an
 *   archived team are listed (TASK 200, same rule as start_task, see ArchivedTeamActiveSprintMcpTest);
 * - the list is team-scoped, not assignee-scoped: teammates see the same tasks.
 *
 * - The list is ordered by backlogPosition ASC, then id ASC (the order of the Kanban and backlog).
 * - An empty list ({"tasks": []}) when nothing matches or when the developer has no team.
 * - The call changes neither the assignments nor the statuses.
 * - Without a token the call is refused (401) before any tool runs.
 */
final class AvailableTaskListToolTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';
    private const string TOOL = 'list_available_tasks';
    private const array TASK_KEYS = [
        'id', 'title', 'project', 'team', 'type', 'storyPoints', 'status', 'backlogPosition', 'blocked',
        'readyForWork', 'approvalCount', 'requiredApprovals',
    ];

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testListsTodoUnassignedUnblockedTasksOfTheActiveSprintsOfTheDeveloperTeams(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);

        $core = $this->newTeam($alice);
        $sprint = $this->openSprint($core, 1);
        $available = $this->persistTask($core, $alice, sprint: $sprint, backlogPosition: 0);

        $tasks = $this->availableTasks($token);

        self::assertSame([$available], $this->idsOf($tasks));
        $task = $tasks[0];
        foreach (self::TASK_KEYS as $key) {
            self::assertArrayHasKey($key, $task, 'Missing key "'.$key.'" in the listed task.');
        }
        self::assertSame($available, $task['id']);
        self::assertSame('Listed task', $task['title']);
        self::assertSame(['id' => $core->getId(), 'name' => $core->getName()], $task['team']);
        self::assertSame('todo', $task['status']);
        self::assertFalse($task['blocked']);
        self::assertEquals(5.0, $task['storyPoints']);
    }

    public function testOnlyTodoTasksAreListed(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);

        $core = $this->newTeam($alice);
        $sprint = $this->openSprint($core, 1);
        $todo = $this->persistTask($core, $alice, sprint: $sprint, backlogPosition: 0);
        $this->persistTask($core, $alice, sprint: $sprint, status: TaskStatus::InProgress, backlogPosition: 1);
        $this->persistTask($core, $alice, sprint: $sprint, status: TaskStatus::Done, backlogPosition: 2);

        self::assertSame([$todo], $this->idsOf($this->availableTasks($token)));
    }

    public function testAssignedTasksAreNotListed(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $token = $this->tokenOf($alice);

        $core = $this->newTeam($alice, $bob);
        $sprint = $this->openSprint($core, 1);
        $unassigned = $this->persistTask($core, $alice, sprint: $sprint, backlogPosition: 0);
        $this->persistTask($core, $alice, sprint: $sprint, assignees: [$bob], backlogPosition: 1);
        $this->persistTask($core, $alice, sprint: $sprint, assignees: [$alice], backlogPosition: 2);

        self::assertSame([$unassigned], $this->idsOf($this->availableTasks($token)));
    }

    public function testBlockedTasksAreNotListed(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);

        $core = $this->newTeam($alice);
        $sprint = $this->openSprint($core, 1);
        $unblocked = $this->persistTask($core, $alice, sprint: $sprint, backlogPosition: 0);
        $this->persistTask($core, $alice, sprint: $sprint, blocked: true, backlogPosition: 1);

        self::assertSame([$unblocked], $this->idsOf($this->availableTasks($token)));
    }

    public function testOnlyTasksOfActiveSprintsAreListed(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);

        $core = $this->newTeam($alice);
        $closed = $this->closedSprint($core, 1);
        $active = $this->openSprint($core, 2);
        $inActive = $this->persistTask($core, $alice, sprint: $active, backlogPosition: 0);
        $this->persistTask($core, $alice, sprint: $closed, backlogPosition: 1);
        $this->persistTask($core, $alice, backlogPosition: 2);

        self::assertSame([$inActive], $this->idsOf($this->availableTasks($token)));
    }

    public function testTasksOfOtherTeamsAreNotListed(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $token = $this->tokenOf($alice);

        $core = $this->newTeam($alice);
        $bobTeam = $this->newTeam($bob);
        $mine = $this->persistTask($core, $alice, sprint: $this->openSprint($core, 1), backlogPosition: 0);
        $this->persistTask($bobTeam, $bob, sprint: $this->openSprint($bobTeam, 1), backlogPosition: 0);

        self::assertSame([$mine], $this->idsOf($this->availableTasks($token)));
    }

    public function testTasksOfEveryTeamOfTheDeveloperAreListedAndOrderedByBacklogPosition(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);

        $core = $this->newTeam($alice);
        $ops = $this->newTeam($alice);
        $coreTask = $this->persistTask($core, $alice, sprint: $this->openSprint($core, 1), backlogPosition: 2);
        $opsTask = $this->persistTask($ops, $alice, sprint: $this->openSprint($ops, 1), backlogPosition: 1);

        $tasks = $this->availableTasks($token);

        self::assertCount(2, $tasks);
        self::assertSame([$opsTask, $coreTask], $this->idsOf($tasks));
    }

    public function testTeammatesGetTheSameTasks(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');

        $core = $this->newTeam($alice, $bob);
        $task = $this->persistTask($core, $alice, sprint: $this->openSprint($core, 1), backlogPosition: 0);

        self::assertSame([$task], $this->idsOf($this->availableTasks($this->tokenOf($bob))));
    }

    public function testArchivedTasksAreNotListedButTheActiveSprintOfAnArchivedTeamIs(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);

        $core = $this->newTeam($alice);
        $sprint = $this->openSprint($core, 1);
        $kept = $this->persistTask($core, $alice, sprint: $sprint, backlogPosition: 0);
        $this->persistTask($core, $alice, sprint: $sprint, archived: true, backlogPosition: 2);

        $retired = $this->newTeam($alice);
        $ofArchivedTeam = $this->persistTask($retired, $alice, sprint: $this->openSprint($retired, 1), backlogPosition: 1);
        $this->persistTask($retired, $alice, sprint: $this->closedSprint($retired, 0), backlogPosition: 3);
        $this->archiveTeam($retired);

        self::assertSame([$kept, $ofArchivedTeam], $this->idsOf($this->availableTasks($token)));
    }

    public function testListingChangesNoAssignmentNorStatus(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);

        $core = $this->newTeam($alice);
        $task = $this->persistTask($core, $alice, sprint: $this->openSprint($core, 1), backlogPosition: 0);

        $this->availableTasks($token);
        $this->availableTasks($token);

        $em = $this->entityManager();
        $em->clear();
        $reloaded = $em->find(Task::class, $task);
        self::assertNotNull($reloaded);
        self::assertSame(TaskStatus::ToDo, $reloaded->getStatus());
        self::assertSame([], $reloaded->getAssignees());
        self::assertFalse($reloaded->isAssignedTo($this->managed($alice)));
        self::assertFalse($reloaded->isBlocked());
        self::assertSame([$task], $this->idsOf($this->availableTasks($token)));
    }

    public function testDeveloperWithoutTeamGetsAnEmptyList(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $token = $this->tokenOf($alice);

        $bobTeam = $this->newTeam($bob);
        $this->persistTask($bobTeam, $bob, sprint: $this->openSprint($bobTeam, 1), backlogPosition: 0);

        self::assertSame([], $this->availableTasks($token));
    }

    public function testNoAvailableTaskGivesAnEmptyList(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);

        $core = $this->newTeam($alice);
        $this->openSprint($core, 1);

        self::assertSame([], $this->availableTasks($token));
    }

    public function testCallWithoutTokenIsRefused(): void
    {
        $this->register('alice@example.com', 'Alice');

        $this->send($this->message(1, 'tools/call', ['name' => self::TOOL, 'arguments' => new \stdClass()]));

        self::assertResponseStatusCodeSame(401);
        self::assertSame(['error' => 'Authentication required.'], $this->responseJson());
    }

    // ------------------------------------------------------------------ MCP calls

    /**
     * Handshake (initialize, initialized notification), then the single tools/call.
     *
     * @return list<array<string, mixed>> the "tasks" of the structuredContent
     */
    private function availableTasks(string $token): array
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

        $this->send($this->message(2, 'tools/call', ['name' => self::TOOL, 'arguments' => new \stdClass()]), $headers);
        self::assertResponseIsSuccessful();

        $result = $this->rpcResult(2);
        self::assertFalse($result['isError'] ?? false, 'The tool must not report an error.');
        self::assertArrayHasKey('structuredContent', $result);
        self::assertIsArray($result['structuredContent']);
        self::assertArrayHasKey('tasks', $result['structuredContent']);
        self::assertIsArray($result['structuredContent']['tasks']);

        return array_values($result['structuredContent']['tasks']);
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
     * @param array<string, mixed> $message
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
     * The "result" of the JSON-RPC response with the given id, whether the transport answered in
     * JSON or in an event stream.
     *
     * @return array<string, mixed>
     */
    private function rpcResult(int $id): array
    {
        foreach ($this->responseMessages() as $message) {
            if (($message['id'] ?? null) === $id) {
                self::assertArrayHasKey('result', $message, 'The JSON-RPC response must carry a result.');

                return $message['result'];
            }
        }

        self::fail(sprintf('No JSON-RPC response with id %d.', $id));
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

    // ------------------------------------------------------------------ assertions helpers

    /**
     * @param list<array<string, mixed>> $tasks
     *
     * @return list<int>
     */
    private function idsOf(array $tasks): array
    {
        return array_map(static fn (array $task): int => $task['id'], $tasks);
    }

    // ------------------------------------------------------------------ fixtures

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, self::PASSWORD);
    }

    private function tokenOf(Developer $developer): string
    {
        /** @var McpTokenManager $tokens */
        $tokens = static::getContainer()->get(McpTokenManager::class);

        return $tokens->reveal($developer);
    }

    /**
     * @param Developer ...$members
     */
    private function newTeam(Developer ...$members): Team
    {
        $em = $this->entityManager();
        $team = new Team('Available team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        foreach ($members as $member) {
            $team->addMember($this->managed($member));
        }
        $em->persist($team);
        $em->flush();

        return $team;
    }

    private function archiveTeam(Team $team): void
    {
        $em = $this->entityManager();
        $managed = $this->managedTeam($team);
        $managed->archive();
        $em->flush();
        $em->clear();
    }

    private function openSprint(Team $team, int $number): Sprint
    {
        return $this->newSprint($team, $number, closed: false);
    }

    private function closedSprint(Team $team, int $number): Sprint
    {
        return $this->newSprint($team, $number, closed: true);
    }

    private function newSprint(Team $team, int $number, bool $closed): Sprint
    {
        $em = $this->entityManager();
        $sprint = new Sprint($this->managedTeam($team), $number, 'Available sprint '.$number.' '.$this->suffix.' '.bin2hex(random_bytes(3)));
        if ($closed) {
            $sprint->close();
        }
        $em->persist($sprint);
        $em->flush();
        $em->clear();

        return $this->entityManager()->find(Sprint::class, $sprint->getId()) ?? $sprint;
    }

    /**
     * Fixture: a To do task with a fresh project and type, associated with the team (1 approval
     * required), optionally planned in the given sprint, assigned to $assignees, blocked, archived.
     *
     * @param list<Developer> $assignees
     *
     * @return int the ID of the task
     */
    private function persistTask(
        Team $team,
        Developer $creator,
        ?Sprint $sprint = null,
        TaskStatus $status = TaskStatus::ToDo,
        array $assignees = [],
        bool $blocked = false,
        bool $archived = false,
        int $backlogPosition = 0,
    ): int {
        $em = $this->entityManager();
        $project = new Project('Available project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Available type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $em->persist($project);
        $em->persist($type);
        $em->flush();

        $association = new TeamTaskType($this->managedTeam($team), $type);
        $association->changeRequiredApprovals(1);
        $association->changeStoryPointsRequired(false);
        $em->persist($association);

        $task = new Task('Listed task', $project, $this->managedTeam($team), $type, $this->managed($creator));
        $task->setBacklogPosition($backlogPosition);
        $task->setStoryPoints(5.0);
        $task->moveToStatus($status);
        foreach ($assignees as $assignee) {
            $task->assign($this->managed($assignee));
        }
        if ($blocked) {
            $task->block($this->managed($creator), 'Blocked for the test');
        }
        if ($archived) {
            $task->archive($this->managed($creator), 'Archived for the test');
        }
        $em->persist($task);
        $em->flush();

        if (null !== $sprint) {
            $em->persist(SprintOccurrence::planned($this->managedSprint($sprint), $task, 5.0));
            $em->flush();
        }

        $id = (int) $task->getId();
        $em->clear();

        return $id;
    }

    private function managed(Developer $developer): Developer
    {
        $managed = $this->entityManager()->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function managedTeam(Team $team): Team
    {
        $managed = $this->entityManager()->find(Team::class, $team->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function managedSprint(Sprint $sprint): Sprint
    {
        $managed = $this->entityManager()->find(Sprint::class, $sprint->getId());
        self::assertNotNull($managed);

        return $managed;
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
