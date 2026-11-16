<?php

namespace App\Tests\Functional\TeamManagement;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 082: API behind the "Équipes" screen.
 *
 * - GET /api/teams/management -> 200, every team (active and archived) ordered by name then id:
 *   {"id", "name", "archived", "actions": {"archive": bool, "reactivate": bool, "delete": bool}}
 *     archive    = the team is not archived and has had a sprint (active or closed) or is
 *                  referenced by tasks (TASK 127);
 *     reactivate = the team is archived;
 *     delete     = the team never had a sprint and no task references it (TASK 127).
 *   The existing Team JSON ({"id", "name", "archived"}) of the other endpoints is unchanged.
 *
 * Decision on the open point (TeamManagement refuses to delete a team referenced by tasks):
 * the guard is kept and, since TASK 127, "delete" reflects it: a team without sprint but with
 * tasks offers archiving instead, and DELETE still answers the explicit 409 {"error"}.
 *
 * Memberships: the screen calls GET /api/teams/{id}/members, GET /api/developers/assignable
 * (candidates), PUT and DELETE /api/teams/{id}/members/{developerId}; any developer may do it.
 */
final class TeamManagementScreenApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testAnonymousCallIsRejected(): void
    {
        $this->persistTeam('Core');

        $this->client->request('GET', '/api/teams/management');

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
    }

    public function testListsActiveAndArchivedTeamsWithTheirAllowedActions(): void
    {
        $fresh = $this->persistTeam('Delta');
        $running = $this->persistTeam('Alpha');
        $this->persistSprint($running);
        $closed = $this->persistTeam('Charlie');
        $this->persistSprint($closed)->close();
        $archived = $this->persistTeam('Bravo');
        $this->persistSprint($archived)->close();
        $archived->archive();
        $this->entityManager()->flush();
        $this->loginAs('alice@example.com', 'Alice');

        $this->client->request('GET', '/api/teams/management');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([
            ['id' => $running->getId(), 'name' => 'Alpha', 'archived' => false, 'actions' => ['archive' => true, 'reactivate' => false, 'delete' => false]],
            ['id' => $archived->getId(), 'name' => 'Bravo', 'archived' => true, 'actions' => ['archive' => false, 'reactivate' => true, 'delete' => false]],
            ['id' => $closed->getId(), 'name' => 'Charlie', 'archived' => false, 'actions' => ['archive' => true, 'reactivate' => false, 'delete' => false]],
            ['id' => $fresh->getId(), 'name' => 'Delta', 'archived' => false, 'actions' => ['archive' => false, 'reactivate' => false, 'delete' => true]],
        ], $this->responseJson());
    }

    public function testATeamReferencedByTasksWithoutSprintIsNotOfferedForDeletionAndTheRefusalIsExplained(): void
    {
        $team = $this->persistTeam('Core');
        $this->persistTask($team);
        $this->loginAs('alice@example.com', 'Alice');

        $this->client->request('GET', '/api/teams/management');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['archive' => true, 'reactivate' => false, 'delete' => false], $this->responseJson()[0]['actions']);

        $this->client->jsonRequest('DELETE', '/api/teams/'.$team->getId(), ['confirmed' => true]);

        self::assertResponseStatusCodeSame(409);
        $error = $this->responseJson()['error'] ?? null;
        self::assertIsString($error);
        self::assertNotSame('', trim($error));
    }

    public function testActionsFollowTheLifecycleOfATeam(): void
    {
        $this->loginAs('alice@example.com', 'Alice');

        $this->client->jsonRequest('POST', '/api/teams', ['name' => 'Platform']);
        self::assertResponseStatusCodeSame(201);
        $id = $this->responseJson()['id'];

        $this->client->jsonRequest('PATCH', '/api/teams/'.$id, ['name' => 'Platform renamed']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([['id' => $id, 'name' => 'Platform renamed', 'archived' => false, 'actions' => ['archive' => false, 'reactivate' => false, 'delete' => true]]], $this->managementList());

        $team = $this->entityManager()->find(Team::class, $id);
        self::assertNotNull($team);
        $this->persistSprint($team)->close();
        $this->entityManager()->flush();
        self::assertSame(['archive' => true, 'reactivate' => false, 'delete' => false], $this->managementList()[0]['actions']);

        $this->client->request('POST', '/api/teams/'.$id.'/archive');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $id, 'name' => 'Platform renamed', 'archived' => true, 'actions' => ['archive' => false, 'reactivate' => true, 'delete' => false]], $this->managementList()[0]);

        $this->client->request('POST', '/api/teams/'.$id.'/reactivate');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $id, 'name' => 'Platform renamed', 'archived' => false, 'actions' => ['archive' => true, 'reactivate' => false, 'delete' => false]], $this->managementList()[0]);
    }

    public function testTheOtherTeamEndpointsKeepTheirJson(): void
    {
        $team = $this->persistTeam('Core');
        $this->loginAs('alice@example.com', 'Alice');

        $this->client->request('GET', '/api/teams');
        self::assertSame([['id' => $team->getId(), 'name' => 'Core', 'archived' => false]], $this->responseJson());

        $this->client->request('GET', '/api/teams/'.$team->getId());
        self::assertSame(['id' => $team->getId(), 'name' => 'Core', 'archived' => false], $this->responseJson());
    }

    public function testAnyDeveloperManagesTheMembersOfATeamTheyDoNotBelongTo(): void
    {
        $team = $this->persistTeam('Core');
        $bob = $this->register('bob@example.com', 'Bob');
        $this->loginAs('alice@example.com', 'Alice');

        $this->client->request('GET', '/api/teams/'.$team->getId().'/members');
        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->responseJson());

        $this->client->request('GET', '/api/developers/assignable');
        self::assertResponseStatusCodeSame(200);
        self::assertContains($bob->getId(), array_column($this->responseJson(), 'id'));

        $this->client->request('PUT', '/api/teams/'.$team->getId().'/members/'.$bob->getId());
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$bob->getId()], array_column($this->responseJson(), 'id'));

        $this->client->request('GET', '/api/teams/'.$team->getId().'/members');
        self::assertSame([$bob->getId()], array_column($this->responseJson(), 'id'));

        $this->client->request('DELETE', '/api/teams/'.$team->getId().'/members/'.$bob->getId());
        self::assertResponseStatusCodeSame(204);

        $this->client->request('GET', '/api/teams/'.$team->getId().'/members');
        self::assertSame([], $this->responseJson());
    }

    public function testMembersOfAnArchivedTeamCanBeManaged(): void
    {
        $team = $this->persistTeam('Legacy');
        $this->persistSprint($team)->close();
        $team->archive();
        $this->entityManager()->flush();
        $bob = $this->register('bob@example.com', 'Bob');
        $this->loginAs('alice@example.com', 'Alice');

        $this->client->request('PUT', '/api/teams/'.$team->getId().'/members/'.$bob->getId());
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$bob->getId()], array_column($this->responseJson(), 'id'));

        $this->client->request('DELETE', '/api/teams/'.$team->getId().'/members/'.$bob->getId());
        self::assertResponseStatusCodeSame(204);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return list<array<string, mixed>>
     */
    private function managementList(): array
    {
        $this->client->request('GET', '/api/teams/management');
        self::assertResponseStatusCodeSame(200);

        /** @var list<array<string, mixed>> $list */
        $list = $this->responseJson();

        return $list;
    }

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, self::PASSWORD);
    }

    private function loginAs(string $email, string $name): Developer
    {
        $developer = $this->register($email, $name);
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => self::PASSWORD]);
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
        $type = new TaskType('Team screen type');
        $task = new Task('A task', $project, $team, $type, $creator);
        foreach ([$creator, $project, $type, $task] as $entity) {
            $this->entityManager()->persist($entity);
        }
        $this->entityManager()->flush();

        return $task;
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
