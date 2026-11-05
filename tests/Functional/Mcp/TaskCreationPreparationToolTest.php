<?php

namespace App\Tests\Functional\Mcp;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 061: the MCP tool that returns everything needed to prepare a task creation in one call.
 *
 * Called like a real agent: JSON-RPC "tools/call" on POST /mcp, with the personal MCP token of the
 * developer as Bearer token. Tool name "prepare_task_creation", no argument.
 *
 * structuredContent (keys used by these tests):
 *   {
 *     "projects": [{"id", "name", ...}],                       active projects, ordered by name
 *     "teams":    [{"id", "name", ..., "taskTypes": [{"id", "name", ...}]}]
 *   }
 *
 * - Every active project is returned, whatever the teams (projects are not filtered by team).
 * - Only the teams the authenticated developer is a member of are returned; archived teams are not
 *   proposed for task creation (Kanbai.md, section "Équipes" : "Une équipe archivée n'est plus proposée
 *   pour créer des tâches"), so they are not returned either.
 * - Each team lists its associated task types, soft-deleted types excluded; an empty list when none.
 * - Archived projects are not returned.
 * - Without a token the call is refused (401) before any tool runs.
 */
final class TaskCreationPreparationToolTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';
    private const string TOOL = 'prepare_task_creation';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testOneCallReturnsActiveProjectsTeamsOfTheDeveloperAndTheirTypes(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $token = $this->tokenOf($alice);

        $core = $this->persistTeam($this->named('Core'), $alice);
        $ops = $this->persistTeam($this->named('Ops'), $alice);
        $bobTeam = $this->persistTeam($this->named('Bob team'), $bob);
        $bug = $this->persistType($this->named('Bug'));
        $feature = $this->persistType($this->named('Feature'));
        $incident = $this->persistType($this->named('Incident'));
        $this->associate($core, $feature);
        $this->associate($core, $bug);
        $this->associate($ops, $incident);
        $this->associate($bobTeam, $feature);
        // Projects are not linked to any team of Alice: they are still returned.
        $alpha = $this->persistProject($this->named('Alpha'));
        $beta = $this->persistProject($this->named('Beta'));

        $prepared = $this->prepareTaskCreation($token);

        self::assertSame([
            ['id' => $alpha->getId(), 'name' => $alpha->getName()],
            ['id' => $beta->getId(), 'name' => $beta->getName()],
        ], $this->projectsOf($prepared));

        // Bob's team is not returned; Core lists Bug and Feature (ordered by name), Ops lists Incident.
        self::assertSame([
            [
                'id' => $core->getId(),
                'name' => $core->getName(),
                'taskTypes' => [
                    ['id' => $bug->getId(), 'name' => $bug->getName()],
                    ['id' => $feature->getId(), 'name' => $feature->getName()],
                ],
            ],
            [
                'id' => $ops->getId(),
                'name' => $ops->getName(),
                'taskTypes' => [
                    ['id' => $incident->getId(), 'name' => $incident->getName()],
                ],
            ],
        ], $this->teamsOf($prepared));
    }

    public function testArchivedProjectsAreNotReturned(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);

        $active = $this->persistProject($this->named('Active'));
        $this->persistProject($this->named('Archived'), archived: true);

        $prepared = $this->prepareTaskCreation($token);

        self::assertSame([
            ['id' => $active->getId(), 'name' => $active->getName()],
        ], $this->projectsOf($prepared));
    }

    public function testArchivedTeamsAreNotReturned(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);

        $core = $this->persistTeam($this->named('Core'), $alice);
        $bug = $this->persistType($this->named('Bug'));
        $this->associate($core, $bug);
        $this->persistArchivedTeam($this->named('Retired'), $alice);

        $prepared = $this->prepareTaskCreation($token);

        self::assertSame([
            [
                'id' => $core->getId(),
                'name' => $core->getName(),
                'taskTypes' => [['id' => $bug->getId(), 'name' => $bug->getName()]],
            ],
        ], $this->teamsOf($prepared));
    }

    public function testSoftDeletedTypesAreNotReturned(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);

        $core = $this->persistTeam($this->named('Core'), $alice);
        $kept = $this->persistType($this->named('Kept'));
        $deleted = $this->persistType($this->named('Deleted'));
        $this->associate($core, $kept);
        $this->associate($core, $deleted);
        $deleted->markAsDeleted();
        $this->entityManager()->flush();

        $prepared = $this->prepareTaskCreation($token);

        self::assertSame([
            [
                'id' => $core->getId(),
                'name' => $core->getName(),
                'taskTypes' => [['id' => $kept->getId(), 'name' => $kept->getName()]],
            ],
        ], $this->teamsOf($prepared));
    }

    public function testTeamWithoutAssociatedTypeHasAnEmptyTypeList(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->tokenOf($alice);

        $core = $this->persistTeam($this->named('Core'), $alice);

        $prepared = $this->prepareTaskCreation($token);

        self::assertSame([
            ['id' => $core->getId(), 'name' => $core->getName(), 'taskTypes' => []],
        ], $this->teamsOf($prepared));
    }

    public function testDeveloperWithoutTeamGetsTheProjectsAndNoTeam(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $token = $this->tokenOf($alice);

        $bobTeam = $this->persistTeam($this->named('Bob team'), $bob);
        $this->associate($bobTeam, $this->persistType($this->named('Feature')));
        $project = $this->persistProject($this->named('Alpha'));

        $prepared = $this->prepareTaskCreation($token);

        self::assertSame([
            ['id' => $project->getId(), 'name' => $project->getName()],
        ], $this->projectsOf($prepared));
        self::assertSame([], $this->teamsOf($prepared));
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
     * @return array<string, mixed> the structuredContent of the tool result
     */
    private function prepareTaskCreation(string $token): array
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

        return $result['structuredContent'];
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
     * @param array<string, mixed> $prepared
     *
     * @return list<array{id: int, name: string}>
     */
    private function projectsOf(array $prepared): array
    {
        self::assertArrayHasKey('projects', $prepared);
        self::assertIsArray($prepared['projects']);

        return array_map(static fn (array $project): array => [
            'id' => $project['id'],
            'name' => $project['name'],
        ], $prepared['projects']);
    }

    /**
     * @param array<string, mixed> $prepared
     *
     * @return list<array{id: int, name: string, taskTypes: list<array{id: int, name: string}>}>
     */
    private function teamsOf(array $prepared): array
    {
        self::assertArrayHasKey('teams', $prepared);
        self::assertIsArray($prepared['teams']);

        return array_map(function (array $team): array {
            self::assertArrayHasKey('taskTypes', $team, 'Every team must carry its task types.');
            self::assertIsArray($team['taskTypes']);

            return [
                'id' => $team['id'],
                'name' => $team['name'],
                'taskTypes' => array_map(static fn (array $type): array => [
                    'id' => $type['id'],
                    'name' => $type['name'],
                ], $team['taskTypes']),
            ];
        }, $prepared['teams']);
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

    private function persistArchivedTeam(string $name, Developer ...$members): Team
    {
        $team = $this->persistTeam($name, ...$members);
        $team->archive();
        $this->entityManager()->flush();

        return $team;
    }

    private function persistType(string $name): TaskType
    {
        $type = new TaskType($name);
        $this->persistAndFlush($type);

        return $type;
    }

    private function associate(Team $team, TaskType $type): TeamTaskType
    {
        $association = new TeamTaskType($team, $type);
        $this->persistAndFlush($association);

        return $association;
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

    private function persistAndFlush(object $entity): void
    {
        $this->entityManager()->persist($entity);
        $this->entityManager()->flush();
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
