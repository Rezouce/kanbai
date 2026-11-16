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
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * TASK 172: robustness of the MCP tools, called like a real agent (JSON-RPC "tools/call" on
 * POST /mcp with the personal MCP token as Bearer token).
 *
 * - create_task: an unknown team and a team of which the developer is not a member give the same
 *   tool error (the message does not tell whether the team exists; only the team ID it repeats differs).
 * - An unexpected failure (here an I/O error of the attachment storage) is a tool error
 *   (result.isError = true) with the text "Internal error, the operation was not applied.", not the
 *   generic JSON-RPC error of the SDK; nothing is created.
 */
final class McpToolRobustnessTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';
    private const string INTERNAL_ERROR = 'Internal error, the operation was not applied.';

    private KernelBrowser $client;
    private string $suffix;
    private ?string $storageDirectory = null;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (null !== $this->storageDirectory) {
            // The storage directory was replaced by a file: give the directory back.
            new Filesystem()->remove($this->storageDirectory);
        }

        parent::tearDown();
    }

    // ------------------------------------------------------------------ team of create_task

    public function testUnknownTeamAndTeamOfAnotherDeveloperGiveTheSameMessage(): void
    {
        [$token, , $type, $project] = $this->givenCore();
        $bob = $this->register('bob@example.com', 'Bob');
        $bobTeam = $this->persistTeam($this->named('Bob team'), $bob);
        $this->associate($bobTeam, $type, 1);
        $unknownTeamId = 999_999_999;

        $notMember = $this->toolError($this->callTool($token, 'create_task', $this->taskArguments((int) $bobTeam->getId(), $type, $project)));
        $unknown = $this->toolError($this->callTool($token, 'create_task', $this->taskArguments($unknownTeamId, $type, $project)));

        self::assertSame(
            str_replace((string) $bobTeam->getId(), '{id}', $notMember),
            str_replace((string) $unknownTeamId, '{id}', $unknown),
            'The message must not tell whether the team exists.',
        );
        self::assertStringNotContainsString($bobTeam->getName(), $notMember);
        self::assertSame(0, $this->taskCount($bobTeam));
    }

    public function testArchivedTeamOfAnotherDeveloperGivesTheSameMessageAsAnUnknownTeam(): void
    {
        [$token, , $type, $project] = $this->givenCore();
        $bob = $this->register('bob@example.com', 'Bob');
        $bobTeam = $this->persistTeam($this->named('Bob archived team'), $bob);
        $this->associate($bobTeam, $type, 1);
        $bobTeam->archive();
        $this->entityManager()->flush();
        $unknownTeamId = 999_999_999;

        $notMember = $this->toolError($this->callTool($token, 'create_task', $this->taskArguments((int) $bobTeam->getId(), $type, $project)));
        $unknown = $this->toolError($this->callTool($token, 'create_task', $this->taskArguments($unknownTeamId, $type, $project)));

        self::assertSame(
            str_replace((string) $bobTeam->getId(), '{id}', $notMember),
            str_replace((string) $unknownTeamId, '{id}', $unknown),
        );
        self::assertStringNotContainsString($bobTeam->getName(), $notMember);
    }

    // ------------------------------------------------------------------ unexpected failures

    public function testAStorageFailureDuringCreateTaskIsAReadableToolError(): void
    {
        [$token, $team, $type, $project] = $this->givenCore();
        $this->breakStorage();

        $message = $this->callTool($token, 'create_task', $this->taskArguments((int) $team->getId(), $type, $project, [
            'files' => [['name' => 'logs.txt', 'data' => base64_encode('some logs')]],
        ]));

        self::assertSame(self::INTERNAL_ERROR, $this->toolError($message));
        self::assertStringNotContainsString($token, json_encode($message, \JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->taskCount($team), 'Nothing may be created.');
    }

    public function testAStorageFailureDuringAddCommentIsAReadableToolError(): void
    {
        [$token, $team, $type, $project, $alice] = $this->givenCore();
        $task = new Task($this->named('Commented'), $project, $team, $type, $alice);
        $this->persistAndFlush($task);
        $taskId = (int) $task->getId();
        $this->breakStorage();

        $message = $this->callTool($token, 'add_comment', [
            'id' => $taskId,
            'content' => $this->doc('See the logs.'),
            'files' => [['name' => 'logs.txt', 'data' => base64_encode('some logs')]],
        ]);

        self::assertSame(self::INTERNAL_ERROR, $this->toolError($message));
        self::assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM comment WHERE task_id = ?', [$taskId]), 'No comment may be left behind.');
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Replaces the attachment storage directory by a plain file: storing any file fails with an
     * I/O error (the subdirectory cannot be created).
     */
    private function breakStorage(): void
    {
        $directory = static::getContainer()->getParameter('kanbai.storage_dir');
        self::assertIsString($directory);
        self::assertStringContainsString('test', basename($directory), 'Never touch a real storage directory.');

        $filesystem = new Filesystem();
        $filesystem->remove($directory);
        $filesystem->dumpFile($directory, 'not a directory');
        $this->storageDirectory = $directory;
    }

    /**
     * @return array{string, Team, TaskType, Project, Developer}
     */
    private function givenCore(): array
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $team = $this->persistTeam($this->named('Core'), $alice);
        $type = $this->persistType($this->named('Feature'));
        $this->associate($team, $type, 1);
        $project = new Project($this->named('Website'));
        $this->persistAndFlush($project);

        return [$this->tokenOf($alice), $team, $type, $project, $alice];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function taskArguments(int $teamId, TaskType $type, Project $project, array $overrides = []): array
    {
        return array_replace([
            'title' => $this->named('Fix login'),
            'teamId' => $teamId,
            'typeId' => $type->getId(),
            'projectId' => $project->getId(),
            'dod' => $this->doc('The login test passes.'),
        ], $overrides);
    }

    /**
     * @param array<string, mixed> $message
     *
     * @return string the text of the tool error
     */
    private function toolError(array $message): string
    {
        self::assertArrayHasKey('result', $message, 'Expected a tool error result, got: '.json_encode($message));
        self::assertTrue($message['result']['isError'] ?? false, 'The refusal must be reported as a tool error.');
        self::assertArrayNotHasKey('structuredContent', $message['result']);
        $text = $message['result']['content'][0]['text'] ?? null;
        self::assertIsString($text);

        return $text;
    }

    private function taskCount(Team $team): int
    {
        return $this->entityManager()->getRepository(Task::class)->count(['team' => $team]);
    }

    /**
     * Handshake (initialize, initialized notification), then the single tools/call.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed> the JSON-RPC message answering the call (id 2)
     */
    private function callTool(string $token, string $tool, array $arguments): array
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
            'name' => $tool,
            'arguments' => $arguments,
        ]], $headers);

        foreach ($this->responseMessages() as $message) {
            if (($message['id'] ?? null) === 2) {
                return $message;
            }
        }

        self::fail('No JSON-RPC response with id 2.');
    }

    /**
     * @param array<string, mixed>  $message
     * @param array<string, string> $server
     */
    private function send(array $message, array $server = []): void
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
        $response = $this->client->getResponse();
        $content = (string) $response->getContent();
        if (str_starts_with((string) $response->headers->get('Content-Type'), 'text/event-stream')) {
            $messages = [];
            foreach (preg_split('/\R/', $content) ?: [] as $line) {
                if (str_starts_with($line, 'data:')) {
                    $messages[] = json_decode(trim(substr($line, 5)), true, 512, \JSON_THROW_ON_ERROR);
                }
            }

            return $messages;
        }

        $decoded = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        return array_is_list($decoded) ? $decoded : [$decoded];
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
