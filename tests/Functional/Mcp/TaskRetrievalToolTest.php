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
use App\Service\Attachment\AttachmentStorage;
use App\Service\Comment\Comments;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 062: retrieval of one task by its ID, through the MCP tool "get_task".
 *
 * Called like a real agent: JSON-RPC "tools/call" on POST /mcp, with the personal MCP token of the
 * developer as Bearer token. Tool name "get_task", arguments {"id": <int>}.
 *
 * structuredContent (keys used by these tests): the task detail of TASK 070 (TaskDetailApiTest keys:
 * id, title, description, dod, project, team, type, storyPoints, status, backlogPosition, blocked,
 * readyForWork, approvalCount, requiredApprovals, creator, assignees, createdAt, updatedAt, approvals,
 * comments, attachments, blockages), except:
 *   "project": {"id", "name", "url", "archived"}  the full project information (ProjectView), whereas
 *              the detail API keeps {"id", "name"} for "project";
 *   no "actions" (TASK 179: they describe the interface actions, which the MCP does not offer);
 *   "inActiveSprint": bool  the task takes part in an active sprint of its team (TASK 179);
 *   "availableTools": list<string>  the MCP tools applicable to the task for the developer of the
 *              token, among "start_task" and "finish_task" (TASK 179);
 *   attachments (direct ones and those of the comments) without "url" (behind the session
 *              firewall): their "id" is the argument of get_attachment (TASK 179).
 *
 * - The task is returned whatever the teams of the developer (no team membership required).
 * - Every piece of the task is included: comments (oldest first, with their own attachments),
 *   blockage history, approvals, assignees, direct attachments, rich-text documents
 *   (description, DoD) and the DoD.
 * - Refusals are tool errors (result.isError = true, text content = the message), and no data is
 *   returned: "Task not found." for an unknown ID, a physically deleted task, and an archived task
 *   (archived tasks are outside the operational MCP scope; they are not told apart from unknown ones).
 * - A missing or non-integer "id" is refused by the protocol (JSON-RPC error, no result).
 * - Without a token the call is refused (401) before any tool runs.
 */
final class TaskRetrievalToolTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';
    private const string TOOL = 'get_task';
    private const string NOT_FOUND = 'Task not found.';
    private const string DATE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}\+00:00$/';
    private const array DETAIL_KEYS = [
        'id', 'title', 'description', 'dod', 'project', 'team', 'type', 'storyPoints', 'status',
        'backlogPosition', 'blocked', 'readyForWork', 'approvalCount', 'requiredApprovals', 'creator',
        'assignees', 'createdAt', 'updatedAt', 'approvals', 'comments', 'attachments', 'blockages',
        'inActiveSprint', 'availableTools',
    ];

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testTaskIsRetrievableByIdWithAllItsData(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $team = $this->newTeam();
        $type = $this->newType();
        $project = $this->newProject();
        $id = $this->persistTask(creator: $alice, team: $team, type: $type, project: $project, status: TaskStatus::InProgress, requiredApprovals: 1);

        $task = $this->getTask($this->tokenOf($bob), $id);

        foreach (self::DETAIL_KEYS as $key) {
            self::assertArrayHasKey($key, $task, 'Missing key "'.$key.'" in the task.');
        }
        self::assertSame($id, $task['id']);
        self::assertSame('Retrieved task', $task['title']);
        self::assertSame(self::document('Rich description'), $task['description']);
        self::assertSame(self::document('Rich DoD'), $task['dod']);
        self::assertSame(['id' => $team->getId(), 'name' => $team->getName()], $task['team']);
        self::assertSame(['id' => $type->getId(), 'name' => $type->getName()], $task['type']);
        self::assertEquals(5.0, $task['storyPoints']);
        self::assertSame('in_progress', $task['status']);
        self::assertSame(0, $task['backlogPosition']);
        self::assertSame(1, $task['requiredApprovals']);
        self::assertFalse($task['blocked']);
        self::assertMatchesRegularExpression(self::DATE, $task['createdAt']);
        self::assertMatchesRegularExpression(self::DATE, $task['updatedAt']);
        self::assertSame(['id', 'name', 'avatar'], array_keys($task['creator']));
        self::assertSame($alice->getId(), $task['creator']['id']);
        self::assertSame('Alice', $task['creator']['name']);
    }

    public function testAssociatedProjectIsReturnedWithItsInformation(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);
        $project = $this->newProject('https://example.com/project-'.$this->suffix);
        $id = $this->persistTask(creator: $alice, project: $project);

        $task = $this->getTask($token, $id);

        self::assertSame(
            ['id' => $project->getId(), 'name' => $project->getName(), 'url' => 'https://example.com/project-'.$this->suffix, 'archived' => false],
            $task['project'],
        );
    }

    public function testTaskOfAProjectArchivedAfterCreationIsStillReturnedWithTheArchivedFlag(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);
        $project = $this->newProject();
        $id = $this->persistTask(creator: $alice, project: $project);
        $this->updateProject($project->getId(), static function (Project $p): void {
            $p->archive();
        });

        $task = $this->getTask($token, $id);

        self::assertSame(['id' => $project->getId(), 'name' => $project->getName(), 'url' => null, 'archived' => true], $task['project']);
    }

    public function testTaskOfAnotherTeamIsReturnedToADeveloperWhoIsNotMember(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $bobTeam = $this->newTeam($bob);
        $id = $this->persistTask(creator: $bob, team: $bobTeam);

        $task = $this->getTask($this->tokenOf($alice), $id);

        self::assertSame($id, $task['id']);
        self::assertSame(['id' => $bobTeam->getId(), 'name' => $bobTeam->getName()], $task['team']);
    }

    public function testApprovalsAndAssigneesAreIncluded(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $id = $this->persistTask(creator: $alice, requiredApprovals: 1, approvers: [$bob], assignees: [$carol]);

        $task = $this->getTask($this->tokenOf($alice), $id);

        self::assertSame(1, $task['approvalCount']);
        self::assertTrue($task['readyForWork']);
        self::assertCount(1, $task['approvals']);
        self::assertSame(['id', 'name', 'avatar'], array_keys($task['approvals'][0]));
        self::assertSame($bob->getId(), $task['approvals'][0]['id']);
        self::assertSame('Bob', $task['approvals'][0]['name']);
        self::assertCount(1, $task['assignees']);
        self::assertSame($carol->getId(), $task['assignees'][0]['id']);
        self::assertSame('Carol', $task['assignees'][0]['name']);
    }

    /**
     * TASK 195: an approval row of the creator inserted directly in database (legacy data) is counted
     * neither in "approvalCount" nor in "readyForWork", nor listed in "approvals" (same rule as the
     * REST detail and Ready for work).
     */
    public function testAnApprovalOfTheCreatorInsertedInDatabaseIsNeverCounted(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $id = $this->persistTask(creator: $alice, requiredApprovals: 1);
        $this->entityManager()->getConnection()->executeStatement(
            'INSERT INTO approval (task_id, developer_id, approved_at) VALUES (?, ?, NOW())',
            [$id, $alice->getId()],
        );
        $this->entityManager()->clear();

        $task = $this->getTask($this->tokenOf($alice), $id);

        self::assertSame(0, $task['approvalCount']);
        self::assertSame(1, $task['requiredApprovals']);
        self::assertFalse($task['readyForWork']);
        self::assertSame([], $task['approvals']);
    }

    public function testBlockageHistoryIsIncluded(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);
        $id = $this->persistTask(creator: $alice, activeSprint: true, requiredApprovals: 0);
        $this->updateTask($id, function (Task $t) use ($alice): void {
            $developer = $this->managed($alice);
            $t->block($developer, 'First blockage');
            $t->unblock($developer);
            $t->block($developer, 'Second blockage');
        });

        $task = $this->getTask($token, $id);

        self::assertTrue($task['blocked']);
        self::assertCount(2, $task['blockages']);
        [$first, $second] = $task['blockages'];
        self::assertSame(['id', 'comment', 'blockedAt', 'blockedBy', 'unblockedAt', 'unblockedBy'], array_keys($first));
        self::assertSame('First blockage', $first['comment']);
        self::assertMatchesRegularExpression(self::DATE, $first['blockedAt']);
        self::assertSame($alice->getId(), $first['blockedBy']['id']);
        self::assertMatchesRegularExpression(self::DATE, (string) $first['unblockedAt']);
        self::assertSame($alice->getId(), $first['unblockedBy']['id']);
        self::assertSame('Second blockage', $second['comment']);
        self::assertNull($second['unblockedAt']);
        self::assertNull($second['unblockedBy']);
    }

    public function testCommentsAreIncludedOldestFirstWithTheirOwnAttachments(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $token = $this->tokenOf($alice);
        $id = $this->persistTask(creator: $alice);
        $comments = static::getContainer()->get(Comments::class);
        $first = $comments->add($this->managedTask($id), $this->managed($alice), self::document('First comment'));
        $second = $comments->add($this->managedTask($id), $this->managed($bob), self::document('Second comment'));
        static::getContainer()->get(AttachmentStorage::class)->storeForComment($first, $this->managed($bob), 'logs.txt', 'some logs');
        $this->entityManager()->clear();

        $task = $this->getTask($token, $id);

        self::assertCount(2, $task['comments']);
        self::assertSame([$first->getId(), $second->getId()], array_map(static fn (array $c): int => $c['id'], $task['comments']));
        self::assertSame(
            ['id', 'author', 'content', 'attachments', 'sprintOccurrence', 'createdAt', 'updatedAt'],
            array_keys($task['comments'][0]),
        );
        self::assertSame(self::document('First comment'), $task['comments'][0]['content']);
        self::assertSame('Alice', $task['comments'][0]['author']['name']);
        self::assertCount(1, $task['comments'][0]['attachments']);
        self::assertSame('logs.txt', $task['comments'][0]['attachments'][0]['originalName']);
        self::assertArrayNotHasKey('url', $task['comments'][0]['attachments'][0], 'TASK 179: no URL unusable with the MCP token.');
        self::assertSame('Bob', $task['comments'][1]['author']['name']);
        self::assertSame([], $task['comments'][1]['attachments']);
        self::assertSame([], $task['attachments'], 'Comment attachments are not direct attachments of the task.');
    }

    public function testAttachmentsAndRichTextDocumentsAreAccessible(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $token = $this->tokenOf($alice);
        $id = $this->persistTask(creator: $alice);
        $storage = static::getContainer()->get(AttachmentStorage::class);
        $notes = $storage->storeForTask($this->managedTask($id), $this->managed($bob), 'notes.txt', "Some notes\n");
        $schema = $storage->storeForDescription($this->managedTask($id), $this->managed($bob), 'schema.txt', 'schema');
        $checklist = $storage->storeForDod($this->managedTask($id), $this->managed($bob), 'checklist.txt', 'checklist');
        $this->entityManager()->clear();

        $task = $this->getTask($token, $id);

        self::assertSame(self::document('Rich description'), $task['description'], 'The rich description is returned in full.');
        self::assertSame(self::document('Rich DoD'), $task['dod'], 'The rich DoD is returned in full.');
        self::assertSame(
            [$notes->getId(), $schema->getId(), $checklist->getId()],
            array_map(static fn (array $a): int => $a['id'], $task['attachments']),
        );
        self::assertSame(['task', 'description', 'dod'], array_map(static fn (array $a): string => $a['context'], $task['attachments']));
        $first = $task['attachments'][0];
        self::assertSame(['id', 'originalName', 'mimeType', 'size', 'context', 'uploadedBy', 'createdAt'], array_keys($first));
        self::assertSame('notes.txt', $first['originalName']);
        self::assertSame('Bob', $first['uploadedBy']['name']);
    }

    // ------------------------------------------------------------------ MCP view (TASK 179)

    public function testTheInterfaceActionsAreNotReturned(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $id = $this->persistTask(creator: $alice, team: $this->newTeam($alice), activeSprint: true);

        $task = $this->getTask($this->tokenOf($alice), $id);

        self::assertArrayNotHasKey('actions', $task);
    }

    public function testInActiveSprintTellsWhetherTheTaskTakesPartInAnActiveSprint(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);
        $planned = $this->persistTask(creator: $alice, activeSprint: true);
        $backlog = $this->persistTask(creator: $alice);

        self::assertTrue($this->getTask($token, $planned)['inActiveSprint']);
        self::assertFalse($this->getTask($token, $backlog)['inActiveSprint']);
    }

    /**
     * availableTools mirrors the refusals of start_task and finish_task for the developer of the
     * token: calling a listed tool succeeds, calling another one is refused.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function availableTools(): iterable
    {
        yield 'unassigned To do task of my team in the active sprint' => ['todo-unassigned', ['start_task']];
        yield 'To do task assigned to me' => ['todo-mine', ['start_task']];
        yield 'To do task assigned to others only' => ['todo-others', []];
        yield 'To do task of a team I am not a member of' => ['todo-not-member', []];
        yield 'blocked To do task' => ['todo-blocked', []];
        yield 'To do task outside an active sprint' => ['todo-backlog', []];
        yield 'In progress task assigned to me' => ['in-progress-mine', ['finish_task']];
        yield 'In progress task not assigned to me' => ['in-progress-others', []];
        yield 'blocked In progress task assigned to me' => ['in-progress-blocked', []];
        yield 'In progress task outside an active sprint' => ['in-progress-backlog', []];
        yield 'Done task' => ['done', []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('availableTools')]
    public function testAvailableToolsListsTheApplicableMcpTools(string $case, array $expected): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $team = str_ends_with($case, 'not-member') ? $this->newTeam($bob) : $this->newTeam($alice, $bob);
        $status = match (true) {
            str_starts_with($case, 'todo') => TaskStatus::ToDo,
            str_starts_with($case, 'in-progress') => TaskStatus::InProgress,
            default => TaskStatus::Done,
        };
        $assignees = match (true) {
            str_ends_with($case, 'mine'), str_ends_with($case, 'blocked'), str_ends_with($case, 'backlog') && TaskStatus::InProgress === $status, 'done' === $case => [$alice],
            str_ends_with($case, 'others') => [$bob],
            default => [],
        };
        $id = $this->persistTask(creator: $bob, team: $team, status: $status, activeSprint: !str_ends_with($case, 'backlog'), assignees: $assignees);
        if (str_ends_with($case, 'blocked')) {
            $this->updateTask($id, function (Task $t) use ($bob): void {
                $t->block($this->managed($bob), 'Waiting');
            });
        }

        $task = $this->getTask($this->tokenOf($alice), $id);

        self::assertSame($expected, $task['availableTools']);
    }

    public function testUnknownTaskIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');

        $message = $this->call($this->tokenOf($alice), ['id' => 999999999]);

        $this->assertToolRefused($message, self::NOT_FOUND);
    }

    public function testPhysicallyDeletedTaskIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);
        $id = $this->persistTask(creator: $alice);
        $em = $this->entityManager();
        $em->remove($this->managedTask($id));
        $em->flush();
        $em->clear();

        $message = $this->call($token, ['id' => $id]);

        $this->assertToolRefused($message, self::NOT_FOUND);
    }

    public function testArchivedTaskIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);
        $id = $this->persistTask(creator: $alice, archived: true);

        $message = $this->call($token, ['id' => $id]);

        $this->assertToolRefused($message, self::NOT_FOUND);
    }

    public function testMissingOrNonIntegerIdIsRejectedByTheProtocol(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);

        foreach ([new \stdClass(), ['id' => 'abc']] as $arguments) {
            $message = $this->call($token, $arguments);

            self::assertArrayHasKey('error', $message, 'Invalid arguments must produce a JSON-RPC error.');
            self::assertArrayNotHasKey('result', $message);
        }
    }

    public function testCallWithoutTokenIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $id = $this->persistTask(creator: $alice);

        $this->send($this->message(1, 'tools/call', ['name' => self::TOOL, 'arguments' => ['id' => $id]]));

        self::assertResponseStatusCodeSame(401);
        self::assertSame(['error' => 'Authentication required.'], $this->responseJson());
    }

    // ------------------------------------------------------------------ MCP calls

    /**
     * Handshake (initialize, initialized notification), then the single tools/call "get_task".
     *
     * @return array<string, mixed> the structuredContent of the tool result
     */
    private function getTask(string $token, int $id): array
    {
        $message = $this->call($token, ['id' => $id]);

        self::assertArrayHasKey('result', $message, 'The JSON-RPC response must carry a result.');
        $result = $message['result'];
        self::assertFalse($result['isError'] ?? false, 'The tool must not report an error.');
        self::assertArrayHasKey('structuredContent', $result);
        self::assertIsArray($result['structuredContent']);

        return $result['structuredContent'];
    }

    /**
     * Handshake, then tools/call "get_task" with the given arguments.
     *
     * @return array<string, mixed> the JSON-RPC response message (id 2)
     */
    private function call(string $token, mixed $arguments): array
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

        $this->send($this->message(2, 'tools/call', ['name' => self::TOOL, 'arguments' => $arguments]), $headers);
        self::assertResponseIsSuccessful();

        foreach ($this->responseMessages() as $message) {
            if (($message['id'] ?? null) === 2) {
                return $message;
            }
        }

        self::fail('No JSON-RPC response with id 2.');
    }

    /**
     * @param array<string, mixed> $message the JSON-RPC response of the tool call
     */
    private function assertToolRefused(array $message, string $reason): void
    {
        self::assertArrayHasKey('result', $message, 'A refusal is a tool error result, not a JSON-RPC error.');
        self::assertTrue($message['result']['isError'] ?? false, 'The refusal must be reported as a tool error.');
        self::assertSame($reason, $message['result']['content'][0]['text'] ?? null);
        self::assertArrayNotHasKey('structuredContent', $message['result']);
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
     * Every JSON-RPC message of the response, whether the transport answered in JSON or in an event stream.
     *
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
        $team = new Team('Retrieval team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        foreach ($members as $member) {
            $team->addMember($this->managed($member));
        }
        $em->persist($team);
        $em->flush();

        return $team;
    }

    private function newType(): TaskType
    {
        $em = $this->entityManager();
        $type = new TaskType('Retrieval type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $em->persist($type);
        $em->flush();

        return $type;
    }

    private function newProject(?string $url = null): Project
    {
        $em = $this->entityManager();
        $project = new Project('Retrieval project '.$this->suffix.' '.bin2hex(random_bytes(3)), $url);
        $em->persist($project);
        $em->flush();

        return $project;
    }

    /**
     * Fixture: a task with rich description "Rich description", rich DoD "Rich DoD" and story points 5.
     * Optionally in a fresh team/type/project (or the given ones), in an active sprint, approved by
     * $approvers, assigned to $assignees, archived. The team is fresh with no member unless given.
     *
     * @param list<Developer> $approvers
     * @param list<Developer> $assignees
     *
     * @return int the ID of the task
     */
    private function persistTask(
        Developer $creator,
        ?Team $team = null,
        ?TaskType $type = null,
        ?Project $project = null,
        TaskStatus $status = TaskStatus::ToDo,
        bool $activeSprint = false,
        int $requiredApprovals = 0,
        array $approvers = [],
        array $assignees = [],
        bool $archived = false,
    ): int {
        $em = $this->entityManager();
        $team ??= $this->newTeam();
        $type ??= $this->newType();
        $project ??= $this->newProject();

        $association = new TeamTaskType($this->managedTeam($team), $this->managedType($type));
        $association->changeRequiredApprovals($requiredApprovals);
        $association->changeStoryPointsRequired(false);
        $em->persist($association);

        $task = new Task('Retrieved task', $this->managedProject($project), $this->managedTeam($team), $this->managedType($type), $this->managed($creator));
        $task->setBacklogPosition(0);
        $task->setDescription(self::document('Rich description'));
        $task->setDod(self::document('Rich DoD'));
        $task->setStoryPoints(5.0);
        $task->moveToStatus($status);
        foreach ($approvers as $approver) {
            $task->approve($this->managed($approver));
        }
        foreach ($assignees as $assignee) {
            $task->assign($this->managed($assignee));
        }
        if ($archived) {
            $task->archive($this->managed($creator), 'Archived for the test');
        }
        $em->persist($task);
        $em->flush();

        if ($activeSprint) {
            $sprint = new Sprint($this->managedTeam($team), 1, 'Sprint 1 - '.$this->suffix.' '.bin2hex(random_bytes(3)));
            $em->persist($sprint);
            $em->persist(SprintOccurrence::planned($sprint, $task, 5.0));
            $em->flush();
        }

        $id = (int) $task->getId();
        $em->clear();

        return $id;
    }

    /**
     * @param callable(Task): void $change applied to a freshly loaded task, then flushed
     */
    private function updateTask(int $id, callable $change): void
    {
        $em = $this->entityManager();
        $task = $em->find(Task::class, $id);
        self::assertNotNull($task);
        $change($task);
        $em->flush();
        $em->clear();
    }

    private function updateProject(int $id, callable $change): void
    {
        $em = $this->entityManager();
        $project = $em->find(Project::class, $id);
        self::assertNotNull($project);
        $change($project);
        $em->flush();
        $em->clear();
    }

    private function managedTask(int $id): Task
    {
        $task = $this->entityManager()->find(Task::class, $id);
        self::assertNotNull($task);

        return $task;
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

    private function managedType(TaskType $type): TaskType
    {
        $managed = $this->entityManager()->find(TaskType::class, $type->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function managedProject(Project $project): Project
    {
        $managed = $this->entityManager()->find(Project::class, $project->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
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
