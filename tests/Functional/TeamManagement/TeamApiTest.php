<?php

namespace App\Tests\Functional\TeamManagement;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 018: team management API. Any authenticated developer may do everything
 * (membership not required); anonymous calls get the JSON 401 of the firewall.
 *
 * Team JSON: {"id": int, "name": string, "archived": bool}.
 *
 * - GET    /api/teams                      -> 200, active teams only, ordered by name.
 * - GET    /api/teams?includeArchived=1    -> 200, all teams, ordered by name.
 * - GET    /api/teams/{id}                 -> 200 (archived teams too), 404 unknown.
 * - POST   /api/teams {"name"}             -> 201 team (trimmed name), 422 blank/missing.
 * - PATCH  /api/teams/{id} {"name"}        -> 200 team (trimmed name, archived teams too), 422 blank.
 * - DELETE /api/teams/{id}                 -> 204 when the team never had a sprint and has no task
 *                                             (memberships + type associations removed with it);
 *                                             409 {"error"} otherwise (two distinct messages:
 *                                             has sprint -> archive instead; has tasks).
 * - POST   /api/teams/{id}/archive         -> 200 team (archived: true) when the team has had a
 *                                             sprint (active or closed), idempotent; 409 {"error"}
 *                                             otherwise. Nothing is deleted.
 * - POST   /api/teams/{id}/reactivate      -> 200 team (archived: false), idempotent.
 */
final class TeamApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    // ---------------------------------------------------------------- authentication

    /**
     * @param array<string, mixed>|null $payload
     */
    #[DataProvider('routes')]
    public function testAnonymousCallsAreRejected(string $method, string $path, ?array $payload): void
    {
        $team = $this->persistTeam('Core');
        $this->persistSprint($team);
        $url = str_replace('{id}', (string) $team->getId(), $path);

        if (null === $payload) {
            $this->client->request($method, $url);
        } else {
            $this->client->jsonRequest($method, $url, $payload);
        }

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());

        $reloaded = $this->findTeam($team->getId());
        self::assertNotNull($reloaded);
        self::assertSame('Core', $reloaded->getName());
        self::assertFalse($reloaded->isArchived());
        self::assertSame(1, $this->countTeams());
    }

    /**
     * @return iterable<string, array{string, string, ?array<string, mixed>}>
     */
    public static function routes(): iterable
    {
        yield 'list' => ['GET', '/api/teams', null];
        yield 'list with archived' => ['GET', '/api/teams?includeArchived=1', null];
        yield 'show' => ['GET', '/api/teams/{id}', null];
        yield 'create' => ['POST', '/api/teams', ['name' => 'Platform']];
        yield 'rename' => ['PATCH', '/api/teams/{id}', ['name' => 'Platform']];
        yield 'delete' => ['DELETE', '/api/teams/{id}', null];
        yield 'archive' => ['POST', '/api/teams/{id}/archive', null];
        yield 'reactivate' => ['POST', '/api/teams/{id}/reactivate', null];
    }

    // ---------------------------------------------------------------- list / show

    public function testListReturnsActiveTeamsOrderedByName(): void
    {
        $charlie = $this->persistTeam('Charlie');
        $alpha = $this->persistTeam('Alpha');
        $archived = $this->persistTeam('Bravo');
        $this->persistSprint($archived);
        $archived->archive();
        $this->entityManager()->flush();
        $this->loginAsAnyDeveloper();

        $this->client->request('GET', '/api/teams');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([
            ['id' => $alpha->getId(), 'name' => 'Alpha', 'archived' => false],
            ['id' => $charlie->getId(), 'name' => 'Charlie', 'archived' => false],
        ], $this->responseJson());
    }

    public function testListWithArchivedReturnsAllTeamsOrderedByName(): void
    {
        $charlie = $this->persistTeam('Charlie');
        $alpha = $this->persistTeam('Alpha');
        $bravo = $this->persistTeam('Bravo');
        $this->persistSprint($bravo);
        $bravo->archive();
        $this->entityManager()->flush();
        $this->loginAsAnyDeveloper();

        $this->client->request('GET', '/api/teams?includeArchived=1');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            ['id' => $alpha->getId(), 'name' => 'Alpha', 'archived' => false],
            ['id' => $bravo->getId(), 'name' => 'Bravo', 'archived' => true],
            ['id' => $charlie->getId(), 'name' => 'Charlie', 'archived' => false],
        ], $this->responseJson());
    }

    public function testListIsEmptyWhenThereIsNoTeam(): void
    {
        $this->loginAsAnyDeveloper();

        $this->client->request('GET', '/api/teams');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->responseJson());
    }

    public function testShowReturnsATeam(): void
    {
        $team = $this->persistTeam('Core');
        $this->loginAsAnyDeveloper();

        $this->client->request('GET', '/api/teams/'.$team->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['id' => $team->getId(), 'name' => 'Core', 'archived' => false], $this->responseJson());
    }

    public function testShowReturnsAnArchivedTeam(): void
    {
        $team = $this->persistArchivedTeam('Legacy');
        $this->loginAsAnyDeveloper();

        $this->client->request('GET', '/api/teams/'.$team->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $team->getId(), 'name' => 'Legacy', 'archived' => true], $this->responseJson());
    }

    public function testUnknownTeamIsNotFound(): void
    {
        $this->loginAsAnyDeveloper();

        foreach ([
            ['GET', '', null],
            ['PATCH', '', ['name' => 'Platform']],
            ['DELETE', '', null],
            ['POST', '/archive', null],
            ['POST', '/reactivate', null],
        ] as [$method, $suffix, $payload]) {
            $url = '/api/teams/999999999'.$suffix;
            if (null === $payload) {
                $this->client->request($method, $url);
            } else {
                $this->client->jsonRequest($method, $url, $payload);
            }

            self::assertResponseStatusCodeSame(404, $method.' '.$url);
        }
    }

    // ---------------------------------------------------------------- create

    public function testAnyDeveloperCreatesATeam(): void
    {
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('POST', '/api/teams', ['name' => '  Platform  ']);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        self::assertIsInt($json['id']);
        self::assertSame(['id' => $json['id'], 'name' => 'Platform', 'archived' => false], $json);

        $team = $this->findTeam($json['id']);
        self::assertNotNull($team);
        self::assertSame('Platform', $team->getName());
        self::assertFalse($team->isArchived());
        // The creator is not made a member: membership is managed separately (TASK 019).
        self::assertCount(0, $team->getMembers());
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidNames')]
    public function testCreationWithAnInvalidNameIsRejected(array $payload): void
    {
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('POST', '/api/teams', $payload);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->countTeams());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidNames(): iterable
    {
        yield 'empty' => [['name' => '']];
        yield 'whitespace' => [['name' => '   ']];
        yield 'missing' => [[]];
        yield 'too long' => [['name' => str_repeat('a', 256)]];
    }

    // ---------------------------------------------------------------- rename

    public function testAnyDeveloperRenamesATeam(): void
    {
        $team = $this->persistTeam('Core');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('PATCH', '/api/teams/'.$team->getId(), ['name' => '  Platform  ']);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['id' => $team->getId(), 'name' => 'Platform', 'archived' => false], $this->responseJson());
        self::assertSame('Platform', $this->findTeam($team->getId())?->getName());
    }

    public function testAnArchivedTeamCanBeRenamedAndStaysArchived(): void
    {
        $team = $this->persistArchivedTeam('Legacy');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('PATCH', '/api/teams/'.$team->getId(), ['name' => 'Old core']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $team->getId(), 'name' => 'Old core', 'archived' => true], $this->responseJson());
        self::assertTrue($this->findTeam($team->getId())?->isArchived());
    }

    public function testRenameIgnoresTheArchivedField(): void
    {
        $team = $this->persistTeam('Core');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('PATCH', '/api/teams/'.$team->getId(), ['name' => 'Platform', 'archived' => true]);

        self::assertResponseStatusCodeSame(200);
        self::assertFalse($this->responseJson()['archived']);
        self::assertFalse($this->findTeam($team->getId())?->isArchived());
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidNames')]
    public function testRenameWithAnInvalidNameIsRejected(array $payload): void
    {
        $team = $this->persistTeam('Core');
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('PATCH', '/api/teams/'.$team->getId(), $payload);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Core', $this->findTeam($team->getId())?->getName());
    }

    // ---------------------------------------------------------------- delete

    public function testATeamWithoutSprintNorTaskIsDeleted(): void
    {
        $team = $this->persistTeam('Core');
        $developer = $this->loginAsAnyDeveloper();
        $team->addMember($this->entityManager()->find(Developer::class, $developer->getId()));
        $type = new TaskType('Team API type');
        $this->entityManager()->persist($type);
        $this->entityManager()->persist(new TeamTaskType($team, $type));
        $this->entityManager()->flush();
        $teamId = $team->getId();

        $this->client->jsonRequest('DELETE', '/api/teams/'.$teamId, ['confirmed' => true]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', (string) $this->client->getResponse()->getContent());
        self::assertNull($this->findTeam($teamId));
        self::assertSame(0, $this->countRows('team_member', $teamId));
        self::assertSame(0, $this->countRows('team_task_type', $teamId));

        $this->client->request('GET', '/api/teams/'.$teamId);
        self::assertResponseStatusCodeSame(404);
    }

    public function testATeamThatHadASprintCannotBeDeleted(): void
    {
        $team = $this->persistTeam('Core');
        $sprint = $this->persistSprint($team);
        $sprint->close();
        $this->entityManager()->flush();
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('DELETE', '/api/teams/'.$team->getId(), ['confirmed' => true]);

        $this->assertConflict();
        self::assertNotNull($this->findTeam($team->getId()));
    }

    public function testATeamWithTasksCannotBeDeleted(): void
    {
        $team = $this->persistTeam('Core');
        $this->persistTask($team);
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('DELETE', '/api/teams/'.$team->getId(), ['confirmed' => true]);

        $this->assertConflict();
        self::assertNotNull($this->findTeam($team->getId()));
        self::assertSame(1, $this->countRows('task', $team->getId()));
    }

    public function testTheTwoDeletionRefusalsAreExplainedDifferently(): void
    {
        $withSprint = $this->persistTeam('Core');
        $this->persistSprint($withSprint);
        $withTasks = $this->persistTeam('Platform');
        $this->persistTask($withTasks);
        $this->loginAsAnyDeveloper();

        $this->client->jsonRequest('DELETE', '/api/teams/'.$withSprint->getId(), ['confirmed' => true]);
        $this->assertConflict();
        $sprintError = $this->responseJson()['error'];

        $this->client->jsonRequest('DELETE', '/api/teams/'.$withTasks->getId(), ['confirmed' => true]);
        $this->assertConflict();
        $tasksError = $this->responseJson()['error'];

        self::assertNotSame($sprintError, $tasksError);
    }

    // ---------------------------------------------------------------- archive / reactivate

    public function testATeamThatHadASprintIsArchivedWithoutDeletingAnything(): void
    {
        $team = $this->persistTeam('Core');
        $developer = $this->loginAsAnyDeveloper();
        $team->addMember($this->entityManager()->find(Developer::class, $developer->getId()));
        $type = new TaskType('Team API type');
        $this->entityManager()->persist($type);
        $this->entityManager()->persist(new TeamTaskType($team, $type));
        $this->entityManager()->flush();
        $sprint = $this->persistSprint($team);
        $sprint->close();
        $this->entityManager()->flush();
        $this->persistTask($team);

        $this->client->request('POST', '/api/teams/'.$team->getId().'/archive');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['id' => $team->getId(), 'name' => 'Core', 'archived' => true], $this->responseJson());
        self::assertTrue($this->findTeam($team->getId())?->isArchived());
        self::assertSame(1, $this->countRows('team_member', $team->getId()));
        self::assertSame(1, $this->countRows('team_task_type', $team->getId()));
        self::assertSame(1, $this->countRows('sprint', $team->getId()));
        self::assertSame(1, $this->countRows('task', $team->getId()));
    }

    public function testATeamWithAnActiveSprintIsArchived(): void
    {
        $team = $this->persistTeam('Core');
        $this->persistSprint($team);
        $this->loginAsAnyDeveloper();

        $this->client->request('POST', '/api/teams/'.$team->getId().'/archive');

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($this->responseJson()['archived']);
    }

    public function testATeamThatNeverHadASprintNorATaskCannotBeArchived(): void
    {
        // TASK 127: such a team is deleted, not archived.
        $team = $this->persistTeam('Core');
        $this->loginAsAnyDeveloper();

        $this->client->request('POST', '/api/teams/'.$team->getId().'/archive');

        $this->assertConflict();
        // TASK 162: the message states the actual rule (neither sprint nor task), not only the sprint.
        self::assertSame(
            ['error' => 'Team "Core" has neither a sprint nor a task and cannot be archived: delete it instead.'],
            $this->responseJson(),
        );
        self::assertFalse($this->findTeam($team->getId())?->isArchived());
    }

    public function testATeamThatNeverHadASprintButHasTasksCanBeArchived(): void
    {
        // TASK 127: it cannot be deleted (tasks), so archiving is allowed.
        $team = $this->persistTeam('Core');
        $this->persistTask($team);
        $this->loginAsAnyDeveloper();

        $this->client->request('POST', '/api/teams/'.$team->getId().'/archive');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $team->getId(), 'name' => 'Core', 'archived' => true], $this->responseJson());
        self::assertTrue($this->findTeam($team->getId())?->isArchived());
    }

    public function testArchivingIsIdempotent(): void
    {
        $team = $this->persistArchivedTeam('Legacy');
        $this->loginAsAnyDeveloper();

        $this->client->request('POST', '/api/teams/'.$team->getId().'/archive');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $team->getId(), 'name' => 'Legacy', 'archived' => true], $this->responseJson());
    }

    public function testAnyDeveloperReactivatesATeam(): void
    {
        $team = $this->persistArchivedTeam('Legacy');
        $this->loginAsAnyDeveloper();

        $this->client->request('POST', '/api/teams/'.$team->getId().'/reactivate');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['id' => $team->getId(), 'name' => 'Legacy', 'archived' => false], $this->responseJson());
        self::assertFalse($this->findTeam($team->getId())?->isArchived());
        self::assertSame(1, $this->countRows('sprint', $team->getId()));

        $this->client->request('GET', '/api/teams');
        self::assertSame([['id' => $team->getId(), 'name' => 'Legacy', 'archived' => false]], $this->responseJson());
    }

    public function testReactivationIsIdempotent(): void
    {
        $team = $this->persistTeam('Core');
        $this->loginAsAnyDeveloper();

        $this->client->request('POST', '/api/teams/'.$team->getId().'/reactivate');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $team->getId(), 'name' => 'Core', 'archived' => false], $this->responseJson());
    }

    // ---------------------------------------------------------------- helpers

    private function assertConflict(): void
    {
        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $error = $this->responseJson()['error'] ?? null;
        self::assertIsString($error);
        self::assertNotSame('', trim($error));
    }

    /**
     * Logs in a developer who is a member of no team.
     */
    private function loginAsAnyDeveloper(): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $developer = $registration->register('alice@example.com', 'Alice', self::PASSWORD);

        $this->client->jsonRequest('POST', '/api/login', ['email' => 'alice@example.com', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);

        return $developer;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function persistTeam(string $name): Team
    {
        $team = new Team($name);
        $this->entityManager()->persist($team);
        $this->entityManager()->flush();

        return $team;
    }

    private function persistArchivedTeam(string $name): Team
    {
        $team = $this->persistTeam($name);
        $sprint = $this->persistSprint($team);
        $sprint->close();
        $team->archive();
        $this->entityManager()->flush();

        return $team;
    }

    private function persistSprint(Team $team): Sprint
    {
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$team->getName());
        $this->entityManager()->persist($sprint);
        $this->entityManager()->flush();

        return $sprint;
    }

    private function persistTask(Team $team): Task
    {
        $creator = new Developer(\sprintf('creator-%s@example.com', bin2hex(random_bytes(4))), 'Creator');
        $creator->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $project = new Project('Kanbai '.bin2hex(random_bytes(4)));
        $type = new TaskType('Team API type');
        $task = new Task('A task', $project, $team, $type, $creator);
        foreach ([$creator, $project, $type, $task] as $entity) {
            $this->entityManager()->persist($entity);
        }
        $this->entityManager()->flush();

        return $task;
    }

    private function findTeam(?int $id): ?Team
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();

        return $entityManager->find(Team::class, $id);
    }

    private function countTeams(): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM team');
    }

    private function countRows(string $table, ?int $teamId): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne(
            \sprintf('SELECT COUNT(*) FROM %s WHERE team_id = ?', $table),
            [$teamId],
        );
    }

    /**
     * @return array<mixed>
     */
    private function responseJson(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
