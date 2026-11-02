<?php

namespace App\Tests\Functional\TeamMembership;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 019: team memberships through the API. Any authenticated developer may change
 * anyone's memberships in any team (they need not be a member themselves); anonymous
 * calls get the JSON 401 of the firewall.
 *
 * Member JSON = the shape of GET /api/developers: {"id", "email", "name", "avatar", "active"}.
 * Team JSON = {"id", "name", "archived"}.
 *
 * - GET    /api/teams/{teamId}/members                -> 200 members ordered by name,
 *                                                        deactivated ones included;
 *                                                        archived teams too; 404 unknown team.
 * - PUT    /api/teams/{teamId}/members/{developerId}  -> 200 the updated member list (same
 *                                                        shape/order as GET); idempotent;
 *                                                        404 unknown team or developer.
 * - DELETE /api/teams/{teamId}/members/{developerId}  -> 204 empty body; idempotent (not a
 *                                                        member -> 204); 404 unknown team or
 *                                                        developer.
 * - GET    /api/developers/{developerId}/teams        -> 200 the teams of the developer
 *                                                        (archived ones included) ordered by
 *                                                        name; 404 unknown developer.
 *
 * Removing a membership changes no task, assignment, approval, blockage, sprint or sprint
 * occurrence.
 */
final class TeamMembershipApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    // ---------------------------------------------------------------- authentication

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function routes(): iterable
    {
        yield 'list members' => ['GET', '/api/teams/{team}/members'];
        yield 'add member' => ['PUT', '/api/teams/{team}/members/{developer}'];
        yield 'remove member' => ['DELETE', '/api/teams/{team}/members/{developer}'];
        yield 'teams of a developer' => ['GET', '/api/developers/{developer}/teams'];
    }

    /**
     * PUT targets a non-member (Bob), the others a member (Alice): a refused call changes nothing.
     */
    #[DataProvider('routes')]
    public function testAnonymousCallsAreRejected(string $method, string $path): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $team = $this->persistTeam('Core', $alice);

        $this->client->request($method, $this->url($path, $team, 'PUT' === $method ? $bob : $alice));

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([$alice->getId()], $this->memberIds($team));
    }

    // ---------------------------------------------------------------- list members

    public function testMembersAreListedByNameIncludingDeactivatedOnes(): void
    {
        $carol = $this->register('carol@example.com', 'Carol');
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $carol, $alice, $bob);
        $this->persistTeam('Platform', $this->findDeveloper($alice->getId()));
        $this->deactivateDirectly($carol->getId());
        $this->loginAs('dave@example.com');

        $this->client->request('GET', '/api/teams/'.$team->getId().'/members');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([
            ['id' => $alice->getId(), 'email' => 'alice@example.com', 'name' => 'Alice', 'avatar' => null, 'active' => true],
            ['id' => $bob->getId(), 'email' => 'bob@example.com', 'name' => 'Bob', 'avatar' => null, 'active' => true],
            ['id' => $carol->getId(), 'email' => 'carol@example.com', 'name' => 'Carol', 'avatar' => null, 'active' => false],
        ], $this->responseJson());
    }

    public function testATeamWithoutMemberHasAnEmptyList(): void
    {
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core');
        $this->loginAs('dave@example.com');

        $this->client->request('GET', '/api/teams/'.$team->getId().'/members');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->responseJson());
    }

    public function testMembersOfAnArchivedTeamAreListed(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistArchivedTeam('Legacy', $alice);
        $this->loginAs('dave@example.com');

        $this->client->request('GET', '/api/teams/'.$team->getId().'/members');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([$alice->getId()], array_column($this->responseJson(), 'id'));
    }

    // ---------------------------------------------------------------- add

    public function testAnyDeveloperAddsAnotherDeveloperToATeamTheyDoNotBelongTo(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $bob);
        $this->loginAs('dave@example.com');

        $this->client->request('PUT', '/api/teams/'.$team->getId().'/members/'.$alice->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([
            ['id' => $alice->getId(), 'email' => 'alice@example.com', 'name' => 'Alice', 'avatar' => null, 'active' => true],
            ['id' => $bob->getId(), 'email' => 'bob@example.com', 'name' => 'Bob', 'avatar' => null, 'active' => true],
        ], $this->responseJson());
        self::assertSame([$alice->getId(), $bob->getId()], $this->memberIds($team));
    }

    public function testADeveloperAddsThemselves(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core');
        $this->loginAs('dave@example.com');

        $this->client->request('PUT', '/api/teams/'.$team->getId().'/members/'.$dave->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertSame([$dave->getId()], array_column($this->responseJson(), 'id'));
        self::assertSame([$dave->getId()], $this->memberIds($team));
    }

    public function testAddingAnExistingMemberIsIdempotent(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $alice);
        $this->loginAs('dave@example.com');

        $this->client->request('PUT', '/api/teams/'.$team->getId().'/members/'.$alice->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertSame([$alice->getId()], array_column($this->responseJson(), 'id'));
        self::assertSame(1, $this->countMembershipRows($team->getId(), $alice->getId()));
    }

    public function testADeveloperCanBelongToSeveralTeams(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('dave@example.com', 'Dave');
        $platform = $this->persistTeam('Platform');
        $core = $this->persistTeam('Core');
        $this->persistTeam('Mobile');
        $this->loginAs('dave@example.com');

        $this->client->request('PUT', '/api/teams/'.$platform->getId().'/members/'.$alice->getId());
        self::assertResponseStatusCodeSame(200);
        $this->client->request('PUT', '/api/teams/'.$core->getId().'/members/'.$alice->getId());
        self::assertResponseStatusCodeSame(200);

        self::assertSame([$alice->getId()], $this->memberIds($platform));
        self::assertSame([$alice->getId()], $this->memberIds($core));

        $this->client->request('GET', '/api/developers/'.$alice->getId().'/teams');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([
            ['id' => $core->getId(), 'name' => 'Core', 'archived' => false],
            ['id' => $platform->getId(), 'name' => 'Platform', 'archived' => false],
        ], $this->responseJson());
    }

    // ---------------------------------------------------------------- remove

    public function testAnyDeveloperRemovesAnotherDeveloperFromATeamTheyDoNotBelongTo(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $alice, $bob);
        $this->loginAs('dave@example.com');

        $this->client->request('DELETE', '/api/teams/'.$team->getId().'/members/'.$alice->getId());

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', (string) $this->client->getResponse()->getContent());
        self::assertSame([$bob->getId()], $this->memberIds($team));

        $this->client->request('GET', '/api/teams/'.$team->getId().'/members');
        self::assertSame([$bob->getId()], array_column($this->responseJson(), 'id'));
    }

    public function testRemovingFromOneTeamKeepsTheOtherMemberships(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('dave@example.com', 'Dave');
        $core = $this->persistTeam('Core', $alice);
        $platform = $this->persistTeam('Platform', $this->findDeveloper($alice->getId()));
        $this->loginAs('dave@example.com');

        $this->client->request('DELETE', '/api/teams/'.$core->getId().'/members/'.$alice->getId());

        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->memberIds($core));
        self::assertSame([$alice->getId()], $this->memberIds($platform));

        $this->client->request('GET', '/api/developers/'.$alice->getId().'/teams');
        self::assertSame([['id' => $platform->getId(), 'name' => 'Platform', 'archived' => false]], $this->responseJson());
    }

    public function testRemovingANonMemberIsIdempotent(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $bob);
        $this->loginAs('dave@example.com');

        $this->client->request('DELETE', '/api/teams/'.$team->getId().'/members/'.$alice->getId());

        self::assertResponseStatusCodeSame(204);
        self::assertSame([$bob->getId()], $this->memberIds($team));
    }

    public function testADeveloperRemovesThemselves(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $dave);
        $this->loginAs('dave@example.com');

        $this->client->request('DELETE', '/api/teams/'.$team->getId().'/members/'.$dave->getId());

        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->memberIds($team));
    }

    public function testRemovingAMemberChangesNoTaskAssignmentApprovalBlockageNorSprintHistory(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $creator = $this->register('carol@example.com', 'Carol');
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $alice);
        $task = $this->persistTaskWithHistory($team, $alice, $creator);
        $taskId = $task->getId();
        $before = $this->snapshot($taskId, $team->getId());
        $this->loginAs('dave@example.com');

        $this->client->request('DELETE', '/api/teams/'.$team->getId().'/members/'.$alice->getId());

        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->memberIds($team));
        self::assertSame($before, $this->snapshot($taskId, $team->getId()));

        $reloaded = $this->entityManager()->find(Task::class, $taskId);
        self::assertNotNull($reloaded);
        self::assertSame([$alice->getId()], array_map(static fn (Developer $d): ?int => $d->getId(), $reloaded->getAssignees()));
        self::assertSame([$alice->getId()], array_map(static fn (Developer $d): ?int => $d->getId(), $reloaded->getApprovers()));
        self::assertTrue($reloaded->isBlocked());
        self::assertSame($alice->getId(), $reloaded->getCurrentBlockage()?->getBlockedBy()->getId());
        self::assertSame($team->getId(), $reloaded->getTeam()->getId());
    }

    // ---------------------------------------------------------------- not found

    /**
     * @return iterable<string, array{string}>
     */
    public static function membershipChanges(): iterable
    {
        yield 'add' => ['PUT'];
        yield 'remove' => ['DELETE'];
    }

    #[DataProvider('membershipChanges')]
    public function testUnknownTeamIsNotFound(string $method): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('dave@example.com', 'Dave');
        $this->loginAs('dave@example.com');

        $this->client->request($method, '/api/teams/999999999/members/'.$alice->getId());

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame(0, $this->countAllMembershipRows());
    }

    #[DataProvider('membershipChanges')]
    public function testUnknownDeveloperIsNotFound(string $method): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('dave@example.com', 'Dave');
        $team = $this->persistTeam('Core', $alice);
        $this->loginAs('dave@example.com');

        $this->client->request($method, '/api/teams/'.$team->getId().'/members/999999999');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([$alice->getId()], $this->memberIds($team));
    }

    public function testMembersOfAnUnknownTeamAreNotFound(): void
    {
        $this->register('dave@example.com', 'Dave');
        $this->loginAs('dave@example.com');

        $this->client->request('GET', '/api/teams/999999999/members');

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- teams of a developer

    public function testTeamsOfADeveloperIncludeArchivedOnesOrderedByName(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('dave@example.com', 'Dave');
        $platform = $this->persistTeam('Platform', $alice);
        $legacy = $this->persistArchivedTeam('Legacy', $this->findDeveloper($alice->getId()));
        $this->persistTeam('Core');
        $this->loginAs('dave@example.com');

        $this->client->request('GET', '/api/developers/'.$alice->getId().'/teams');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            ['id' => $legacy->getId(), 'name' => 'Legacy', 'archived' => true],
            ['id' => $platform->getId(), 'name' => 'Platform', 'archived' => false],
        ], $this->responseJson());
    }

    public function testADeveloperWithoutTeamHasAnEmptyList(): void
    {
        $dave = $this->register('dave@example.com', 'Dave');
        $this->persistTeam('Core');
        $this->loginAs('dave@example.com');

        $this->client->request('GET', '/api/developers/'.$dave->getId().'/teams');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->responseJson());
    }

    public function testTeamsOfAnUnknownDeveloperAreNotFound(): void
    {
        $this->register('dave@example.com', 'Dave');
        $this->loginAs('dave@example.com');

        $this->client->request('GET', '/api/developers/999999999/teams');

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- helpers

    private function url(string $path, Team $team, Developer $developer): string
    {
        return str_replace(['{team}', '{developer}'], [(string) $team->getId(), (string) $developer->getId()], $path);
    }

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, self::PASSWORD);
    }

    private function loginAs(string $email): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
    }

    private function persistTeam(string $name, Developer ...$members): Team
    {
        $team = new Team($name);
        foreach ($members as $member) {
            $team->addMember($this->managed($member));
        }
        $this->entityManager()->persist($team);
        $this->entityManager()->flush();

        return $team;
    }

    private function persistArchivedTeam(string $name, Developer ...$members): Team
    {
        $team = $this->persistTeam($name, ...$members);
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$name);
        $this->entityManager()->persist($sprint);
        $this->entityManager()->flush();
        $sprint->close();
        $team->archive();
        $this->entityManager()->flush();

        return $team;
    }

    /**
     * A task of the team assigned to, approved by and blocked by $member, which took part
     * in a closed sprint of the team.
     */
    private function persistTaskWithHistory(Team $team, Developer $member, Developer $creator): Task
    {
        $entityManager = $this->entityManager();
        $member = $this->managed($member);
        $creator = $this->managed($creator);
        $project = new Project('Kanbai');
        $type = new TaskType('Membership type');
        $task = new Task('A task', $project, $team, $type, $creator);
        $task->setStoryPoints(3.0);
        foreach ([$project, $type, $task] as $entity) {
            $entityManager->persist($entity);
        }
        $task->assign($member);
        $task->approve($member);
        $entityManager->flush();
        $task->block($member, 'Waiting for the API');
        $entityManager->flush();

        $sprint = new Sprint($team, 1, 'Sprint 1');
        $occurrence = SprintOccurrence::planned($sprint, $task, 3.0);
        $entityManager->persist($sprint);
        $entityManager->persist($occurrence);
        $entityManager->flush();
        $occurrence->recordClosing(TaskStatus::InProgress, 1.0, 2.0, 'Half done');
        $sprint->close();
        $entityManager->flush();

        return $task;
    }

    /**
     * Raw rows of everything that must survive a membership change.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(?int $taskId, ?int $teamId): array
    {
        $connection = static::getContainer()->get(Connection::class);
        $snapshot = [];
        $snapshot['task'] = $connection->fetchAllAssociative('SELECT * FROM task WHERE id = ?', [$taskId]);
        foreach (['task_assignment', 'approval', 'blockage', 'sprint_occurrence'] as $table) {
            $snapshot[$table] = $connection->fetchAllAssociative(\sprintf('SELECT * FROM %s WHERE task_id = ? ORDER BY id', $table), [$taskId]);
        }
        $snapshot['sprint'] = $connection->fetchAllAssociative('SELECT * FROM sprint WHERE team_id = ? ORDER BY id', [$teamId]);

        foreach (['task', 'task_assignment', 'approval', 'blockage', 'sprint_occurrence', 'sprint'] as $table) {
            self::assertCount(1, $snapshot[$table], $table);
        }

        return $snapshot;
    }

    private function managed(Developer $developer): Developer
    {
        $entityManager = $this->entityManager();
        if ($entityManager->contains($developer)) {
            return $developer;
        }

        $managed = $entityManager->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function deactivateDirectly(?int $id): void
    {
        $developer = $this->findDeveloper($id);
        $developer->deactivate();
        $this->entityManager()->flush();
        $this->entityManager()->clear();
    }

    private function findDeveloper(?int $id): Developer
    {
        $developer = $this->entityManager()->find(Developer::class, $id);
        self::assertNotNull($developer);

        return $developer;
    }

    /**
     * Member ids read from the database, in id order.
     *
     * @return list<int>
     */
    private function memberIds(Team $team): array
    {
        $this->entityManager()->clear();

        return array_map('intval', static::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT developer_id FROM team_member WHERE team_id = ? ORDER BY developer_id',
            [$team->getId()],
        ));
    }

    private function countMembershipRows(?int $teamId, ?int $developerId): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM team_member WHERE team_id = ? AND developer_id = ?',
            [$teamId, $developerId],
        );
    }

    private function countAllMembershipRows(): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM team_member');
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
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
