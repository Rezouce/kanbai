<?php

namespace App\Tests\Functional\Mcp;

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
 * TASK 064: task creation through the MCP tool "create_task".
 *
 * Called like a real agent: JSON-RPC "tools/call" on POST /mcp, with the personal MCP token of the
 * developer as Bearer token. Tool name "create_task", arguments:
 *   {"title": string (required), "teamId": int (required), "typeId": int (required),
 *    "projectId": int (required), "dod": TipTap document (required, non-empty),
 *    "description": TipTap document | null (optional)}
 *
 * Not accepted (refused, nothing created): "storyPoints", "assignees", "projectName" (the MCP takes
 * the project by ID only), and any confirmation of anonymization.
 *
 * structuredContent on success: the task JSON of POST /api/tasks (TASK 026 keys: id, title,
 * description, dod, project {id, name}, team {id, name}, type {id, name}, storyPoints, status,
 * backlogPosition, blocked, readyForWork, approvalCount, requiredApprovals, creator, assignees,
 * createdAt, updatedAt).
 *
 * - The task is created in the backlog only: status "todo", no assignee, storyPoints null,
 *   creator = the developer of the token, backlogPosition = the top of the team backlog.
 * - The team must be an active team of the developer of the token; the type must be associated with
 *   that team (requiredApprovals is the rule of the couple type/team); the project must be an active
 *   existing project.
 * - Title trimmed, 1..255 characters. DoD: required and non-empty (some text). Rich text rules are
 *   the ones of the interface (App\Service\RichText\RichTextValidator).
 * - A refusal is either a JSON-RPC error (invalid parameters) or a tool error (result.isError = true,
 *   the reason as text): both are accepted here. Nothing is created in either case.
 * - Without a token the call is refused (401) before any tool runs.
 */
final class TaskCreationToolTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';
    private const string TOOL = 'create_task';

    private KernelBrowser $client;
    private string $suffix;
    private string $title;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->title = 'Fix login '.$this->suffix;
    }

    // ------------------------------------------------------------------ success

    public function testCreatesATaskWithTheRequiredFieldsOnly(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam($this->named('Core'), $alice);
        $type = $this->persistType($this->named('Feature'));
        $this->associate($team, $type, 2);
        $project = $this->persistProject($this->named('Website'));
        $token = $this->tokenOf($alice);
        $dod = $this->doc('The login test passes.');

        $created = $this->createTask($token, [
            'title' => $this->title,
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectId' => $project->getId(),
            'dod' => $dod,
        ]);

        $expectedKeys = ['id', 'title', 'description', 'dod', 'project', 'team', 'type', 'storyPoints', 'status', 'backlogPosition', 'blocked', 'readyForWork', 'approvalCount', 'requiredApprovals', 'creator', 'assignees', 'version', 'createdAt', 'updatedAt'];
        $actualKeys = array_keys($created);
        sort($expectedKeys);
        sort($actualKeys);
        self::assertSame($expectedKeys, $actualKeys);

        self::assertIsInt($created['id']);
        self::assertSame($this->title, $created['title']);
        self::assertNull($created['description']);
        self::assertSame($dod, $created['dod']);
        self::assertSame(['id' => $project->getId(), 'name' => $project->getName()], $created['project']);
        self::assertSame(['id' => $team->getId(), 'name' => $team->getName()], $created['team']);
        self::assertSame(['id' => $type->getId(), 'name' => $type->getName()], $created['type']);
        self::assertNull($created['storyPoints']);
        self::assertSame('todo', $created['status']);
        self::assertSame(0, $created['backlogPosition']);
        self::assertFalse($created['blocked']);
        self::assertFalse($created['readyForWork']);
        self::assertSame(0, $created['approvalCount']);
        self::assertSame(2, $created['requiredApprovals']);
        self::assertSame(['id' => $alice->getId(), 'name' => 'Alice', 'avatar' => null], $created['creator']);
        self::assertSame([], $created['assignees']);

        $stored = $this->entityManager()->find(Task::class, $created['id']);
        self::assertNotNull($stored, 'The task must be persisted.');
        self::assertSame($alice->getId(), $stored->getCreator()->getId());
        self::assertSame($team->getId(), $stored->getTeam()->getId());
    }

    public function testDescriptionMayBeNull(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam($this->named('Core'), $alice);
        $type = $this->persistType($this->named('Feature'));
        $this->associate($team, $type, 1);
        $project = $this->persistProject($this->named('Website'));

        $created = $this->createTask($this->tokenOf($alice), [
            'title' => $this->title,
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectId' => $project->getId(),
            'description' => null,
            'dod' => $this->doc('Done.'),
        ]);

        self::assertNull($created['description']);
    }

    public function testRichContentIsStoredAsGivenLikeTheInterface(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam($this->named('Core'), $alice);
        $type = $this->persistType($this->named('Feature'));
        $this->associate($team, $type, 2);
        $project = $this->persistProject($this->named('Website'));

        $description = ['type' => 'doc', 'content' => [
            ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Context']]],
            ['type' => 'bulletList', 'content' => [
                ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'See the', 'marks' => [['type' => 'bold']]],
                    ['type' => 'text', 'text' => ' spec', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.com/spec']]]],
                ]]]],
            ]],
        ]];
        $dod = ['type' => 'doc', 'content' => [
            ['type' => 'orderedList', 'content' => [
                ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Tests green']]]]],
            ]],
            ['type' => 'codeBlock', 'attrs' => ['language' => null], 'content' => [['type' => 'text', 'text' => 'php bin/phpunit']]],
        ]];

        $created = $this->createTask($this->tokenOf($alice), [
            'title' => $this->title,
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectId' => $project->getId(),
            'description' => $description,
            'dod' => $dod,
        ]);

        self::assertSame($description, $created['description']);
        self::assertSame($dod, $created['dod']);

        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Task::class, $created['id']);
        self::assertNotNull($stored);
        self::assertSame($description, $stored->getDescription());
        self::assertSame($dod, $stored->getDod());
    }

    public function testTitleIsTrimmed(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam($this->named('Core'), $alice);
        $type = $this->persistType($this->named('Feature'));
        $this->associate($team, $type, 1);
        $project = $this->persistProject($this->named('Website'));

        $created = $this->createTask($this->tokenOf($alice), [
            'title' => '  '.$this->title.'  ',
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectId' => $project->getId(),
            'dod' => $this->doc('Done.'),
        ]);

        self::assertSame($this->title, $created['title']);
    }

    public function testNewTaskGoesFirstInTheTeamBacklog(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam($this->named('Core'), $alice);
        $type = $this->persistType($this->named('Feature'));
        $this->associate($team, $type, 1);
        $project = $this->persistProject($this->named('Website'));
        $this->persistTask($team, $type, $alice, 4);
        $this->persistTask($team, $type, $alice, 2);
        $this->persistTask($team, $type, $alice, -7, archived: true);

        $created = $this->createTask($this->tokenOf($alice), [
            'title' => $this->title,
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectId' => $project->getId(),
            'dod' => $this->doc('Done.'),
        ]);

        // Minimum position of the non-archived tasks of the team (2) minus one.
        self::assertSame(1, $created['backlogPosition']);
    }

    public function testCreatorIsTheDeveloperOfTheToken(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $bobTeam = $this->persistTeam($this->named('Bob team'), $bob);
        $type = $this->persistType($this->named('Feature'));
        $this->associate($bobTeam, $type, 1);
        $project = $this->persistProject($this->named('Website'));

        $created = $this->createTask($this->tokenOf($bob), [
            'title' => $this->title,
            'teamId' => $bobTeam->getId(),
            'typeId' => $type->getId(),
            'projectId' => $project->getId(),
            'dod' => $this->doc('Done.'),
        ]);

        self::assertSame(['id' => $bob->getId(), 'name' => 'Bob', 'avatar' => null], $created['creator']);
        self::assertNotSame($alice->getId(), $created['creator']['id']);
    }

    public function testCallWithoutTokenIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam($this->named('Core'), $alice);
        $type = $this->persistType($this->named('Feature'));
        $this->associate($team, $type, 1);
        $project = $this->persistProject($this->named('Website'));

        $this->send($this->message(1, 'tools/call', ['name' => self::TOOL, 'arguments' => [
            'title' => $this->title,
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectId' => $project->getId(),
            'dod' => $this->doc('Done.'),
        ]]));

        self::assertResponseStatusCodeSame(401);
        self::assertSame(['error' => 'Authentication required.'], $this->responseJson());
        $this->assertNothingCreated($team);
    }

    // ------------------------------------------------------------------ backlog-only / token-owned fields

    public function testStoryPointsCannotBeProvidedByMcp(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();

        $this->assertRefused($token, $this->arguments($team, $type, $project, ['storyPoints' => 3]), $team);
    }

    public function testAssigneesCannotBeProvidedByMcp(): void
    {
        [$token, $team, $type, $project, $alice] = $this->givenCore();

        $this->assertRefused($token, $this->arguments($team, $type, $project, ['assignees' => [$alice->getId()]]), $team);
    }

    public function testProjectNameIsNotAcceptedAndNoProjectIsCreated(): void
    {
        [$token, $team, $type] = $this->givenCore();
        $name = $this->named('Brand new project');

        $this->assertRefused($token, [
            'title' => $this->title,
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectName' => $name,
            'dod' => $this->doc('Done.'),
        ], $team);
        self::assertSame(0, $this->entityManager()->getRepository(Project::class)->count(['name' => $name]));
    }

    // ------------------------------------------------------------------ title

    public function testTitleIsRequired(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();
        $arguments = $this->arguments($team, $type, $project);
        unset($arguments['title']);

        $this->assertRefused($token, $arguments, $team);
    }

    public function testBlankTitleIsRefused(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();

        $this->assertRefused($token, $this->arguments($team, $type, $project, ['title' => " \t "]), $team);
    }

    public function testTooLongTitleIsRefused(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();

        $this->assertRefused($token, $this->arguments($team, $type, $project, ['title' => str_repeat('a', 256)]), $team);
    }

    // ------------------------------------------------------------------ DoD

    public function testDodIsRequired(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();
        $arguments = $this->arguments($team, $type, $project);
        unset($arguments['dod']);

        $this->assertRefused($token, $arguments, $team);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function emptyDodProvider(): iterable
    {
        yield 'null' => [null];
        yield 'document without content' => [['type' => 'doc']];
        yield 'document with an empty list' => [['type' => 'doc', 'content' => []]];
        yield 'empty paragraph' => [['type' => 'doc', 'content' => [['type' => 'paragraph']]]];
        $emptyText = ['type' => 'text', 'text' => ''];
        yield 'empty text' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [$emptyText]]]]];

        yield 'blank text only' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => " \n\t "]]]]]];
        // TASK 172: Unicode blanks are blank too (trim() only removes ASCII ones).
        yield 'non-breaking spaces only' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => "\u{00A0}\u{00A0}\u{00A0}"]]]]]];
        yield 'unicode spaces and zero-width characters only' => [['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => "\u{2003}\u{202F}\u{3000}"]]],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => "\u{200B}\u{FEFF}\u{00A0}"]]],
        ]]];
    }

    /**
     * @param array<string, mixed>|null $dod
     */
    #[DataProvider('emptyDodProvider')]
    public function testEmptyDodIsRefused(?array $dod): void
    {
        [$token, $team, $type, $project] = $this->givenCore();

        $this->assertRefused($token, $this->arguments($team, $type, $project, ['dod' => $dod]), $team);
    }

    public function testInvalidRichTextIsRefused(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();

        // Script node: not part of the whitelist of the interface.
        $this->assertRefused($token, $this->arguments($team, $type, $project, [
            'description' => ['type' => 'doc', 'content' => [['type' => 'script', 'text' => 'alert(1)']]],
        ]), $team);

        // Javascript link: refused as in the interface.
        $this->assertRefused($token, $this->arguments($team, $type, $project, [
            'dod' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'click', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]],
            ]]]],
        ]), $team);
    }

    public function testImagesAndAttachmentsCannotBeReferencedAtCreation(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();

        // A new task has no attachment yet: an image or attachment node is refused, as in the interface.
        $this->assertRefused($token, $this->arguments($team, $type, $project, [
            'description' => ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['attachmentId' => 1]]]],
        ]), $team);
        $this->assertRefused($token, $this->arguments($team, $type, $project, [
            'dod' => ['type' => 'doc', 'content' => [['type' => 'attachment', 'attrs' => ['attachmentId' => 1, 'name' => 'logs.zip']]]],
        ]), $team);
    }

    // ------------------------------------------------------------------ project

    public function testProjectIdIsRequired(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();
        $arguments = $this->arguments($team, $type, $project);
        unset($arguments['projectId']);

        $this->assertRefused($token, $arguments, $team);
    }

    public function testUnknownProjectIsRefused(): void
    {
        [$token, $team, $type] = $this->givenCore();

        $this->assertRefused($token, [
            'title' => $this->title,
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectId' => 999999999,
            'dod' => $this->doc('Done.'),
        ], $team);
    }

    public function testArchivedProjectIsRefused(): void
    {
        [$token, $team, $type] = $this->givenCore();
        $archived = $this->persistProject($this->named('Archived'), archived: true);

        $this->assertRefused($token, [
            'title' => $this->title,
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectId' => $archived->getId(),
            'dod' => $this->doc('Done.'),
        ], $team);
    }

    // ------------------------------------------------------------------ team

    public function testTeamIsRequired(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();
        $arguments = $this->arguments($team, $type, $project);
        unset($arguments['teamId']);

        $this->assertRefused($token, $arguments, $team);
    }

    public function testTeamOfAnotherDeveloperIsRefused(): void
    {
        [$token, , $type, $project] = $this->givenCore();
        $bob = $this->register('bob@example.com', 'Bob');
        $bobTeam = $this->persistTeam($this->named('Bob team'), $bob);
        $this->associate($bobTeam, $type, 1);

        $this->assertRefused($token, $this->arguments($bobTeam, $type, $project), $bobTeam);
    }

    public function testArchivedTeamIsRefused(): void
    {
        [$token, , $type, $project, $alice] = $this->givenCore();
        $retired = $this->persistTeam($this->named('Retired'), $alice);
        $this->associate($retired, $type, 1);
        $retired->archive();
        $this->entityManager()->flush();

        $this->assertRefused($token, $this->arguments($retired, $type, $project), $retired);
    }

    public function testUnknownTeamIsRefused(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();

        $this->assertRefused($token, $this->arguments($team, $type, $project, ['teamId' => 999999999]), $team);
    }

    // ------------------------------------------------------------------ type

    public function testTypeIsRequired(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();
        $arguments = $this->arguments($team, $type, $project);
        unset($arguments['typeId']);

        $this->assertRefused($token, $arguments, $team);
    }

    public function testTypeNotAssociatedWithTheTeamIsRefused(): void
    {
        [$token, $team, , $project] = $this->givenCore();
        $other = $this->persistType($this->named('Not associated'));

        $this->assertRefused($token, $this->arguments($team, $other, $project), $team);
    }

    public function testDeletedTypeIsRefused(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();
        $deleted = $this->persistType($this->named('Deleted'));
        $this->associate($team, $deleted, 1);
        $deleted->markAsDeleted();
        $this->entityManager()->flush();

        $this->assertRefused($token, $this->arguments($team, $deleted, $project), $team);
    }

    // ------------------------------------------------------------------ MCP calls

    /**
     * Team, type (associated, 2 approvals), project and token of a fresh developer "Alice".
     *
     * @return array{0: string, 1: Team, 2: TaskType, 3: Project, 4: Developer}
     */
    private function givenCore(): array
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam($this->named('Core'), $alice);
        $type = $this->persistType($this->named('Feature'));
        $this->associate($team, $type, 2);
        $project = $this->persistProject($this->named('Website'));

        return [$this->tokenOf($alice), $team, $type, $project, $alice];
    }

    /**
     * @return array<string, mixed>
     */
    private function arguments(Team $team, TaskType $type, Project $project, array $overrides = []): array
    {
        return array_replace([
            'title' => $this->title,
            'teamId' => $team->getId(),
            'typeId' => $type->getId(),
            'projectId' => $project->getId(),
            'dod' => $this->doc('The login test passes.'),
        ], $overrides);
    }

    /**
     * @return array<string, mixed> the structuredContent of the tool result
     */
    private function createTask(string $token, array $arguments): array
    {
        $message = $this->callTool($token, $arguments);

        self::assertArrayHasKey('result', $message, 'The tool call must succeed.');
        self::assertFalse($message['result']['isError'] ?? false, 'The tool must not report an error.');
        self::assertArrayHasKey('structuredContent', $message['result']);
        self::assertIsArray($message['result']['structuredContent']);

        return $message['result']['structuredContent'];
    }

    /**
     * A refusal is a JSON-RPC error or a tool error; in both cases nothing is created.
     */
    private function assertRefused(string $token, array $arguments, Team $team): void
    {
        $message = $this->callTool($token, $arguments);

        $refused = \array_key_exists('error', $message)
            || true === ($message['result']['isError'] ?? false);
        self::assertTrue($refused, 'The call must be refused: '.json_encode($message));
        self::assertArrayNotHasKey('structuredContent', $message['result'] ?? []);

        $this->assertNothingCreated($team);
    }

    private function assertNothingCreated(Team $team): void
    {
        $repository = $this->entityManager()->getRepository(Task::class);

        self::assertSame(0, $repository->count(['team' => $team]), 'No task must be created in the team.');
        self::assertSame(0, $repository->count(['title' => $this->title]), 'No task must be created with this title.');
    }

    /**
     * Handshake (initialize, initialized notification), then the single tools/call.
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

    /**
     * @return array<string, mixed>
     */
    private function responseJson(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function doc(string $text): array
    {
        return ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]],
        ]];
    }

    // ------------------------------------------------------------------ persistence helpers

    private function named(string $base): string
    {
        return $base.' '.$this->suffix;
    }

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

    private function persistTeam(string $name, Developer ...$members): Team
    {
        $team = new Team($name);
        foreach ($members as $member) {
            $team->addMember($member);
        }
        $this->persistAndFlush($team);

        return $team;
    }

    private function persistType(string $name): TaskType
    {
        $type = new TaskType($name);
        $this->persistAndFlush($type);

        return $type;
    }

    private function associate(Team $team, TaskType $type, int $requiredApprovals): void
    {
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $this->persistAndFlush($association);
    }

    private function persistProject(string $name, bool $archived = false): Project
    {
        $project = new Project($name);
        if ($archived) {
            $project->archive();
        }
        $this->persistAndFlush($project);

        return $project;
    }

    private function persistTask(Team $team, TaskType $type, Developer $creator, int $position, bool $archived = false): Task
    {
        $project = new Project('Other '.bin2hex(random_bytes(6)));
        $this->persistAndFlush($project);
        $task = new Task('Existing '.bin2hex(random_bytes(4)), $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
        if ($archived) {
            $task->archive();
        }
        $this->persistAndFlush($task);

        return $task;
    }

    private function persistAndFlush(object $entity): void
    {
        $this->entityManager()->persist($entity);
        $this->entityManager()->flush();
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
