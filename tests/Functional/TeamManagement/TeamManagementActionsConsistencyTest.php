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
 * TASK 127: GET /api/teams/management only offers the actions DELETE /api/teams/{id} and
 * POST /api/teams/{id}/archive will accept.
 *
 * Decision (Kanbai.md TASK 018 + orchestrator choice of TASK 018 kept): a team referenced by
 * tasks (archived ones included) is never deleted. So:
 *   delete  = the team never had a sprint AND no task references it;
 *   archive = the team is not archived and has had a sprint (active or closed) OR is referenced
 *             by tasks (product decision: archiving allowed without sprint when tasks exist);
 *   reactivate = the team is archived (unchanged).
 * A team without sprint but with tasks is not deletable (DELETE keeps answering 409 {"error"})
 * but can be archived (200). A team without sprint nor task is deleted, never archived (409).
 * The JSON shape {"id", "name", "archived", "actions": {"archive", "reactivate", "delete"}} is unchanged.
 */
final class TeamManagementActionsConsistencyTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testATeamWithTasksButNoSprintIsNotDeletableButArchivable(): void
    {
        $team = $this->persistTeam('Core');
        $this->persistTask($team);
        $this->loginAs('alice@example.com', 'Alice');

        self::assertSame(
            [['id' => $team->getId(), 'name' => 'Core', 'archived' => false, 'actions' => ['archive' => true, 'reactivate' => false, 'delete' => false]]],
            $this->managementList(),
        );

        $this->client->jsonRequest('DELETE', '/api/teams/'.$team->getId(), ['confirmed' => true]);
        self::assertResponseStatusCodeSame(409);
        $this->assertErrorMessage();

        self::assertSame(
            [['id' => $team->getId(), 'name' => 'Core', 'archived' => false, 'actions' => ['archive' => true, 'reactivate' => false, 'delete' => false]]],
            $this->managementList(),
        );

        $this->client->request('POST', '/api/teams/'.$team->getId().'/archive');
        self::assertResponseStatusCodeSame(200);

        self::assertSame(
            [['id' => $team->getId(), 'name' => 'Core', 'archived' => true, 'actions' => ['archive' => false, 'reactivate' => true, 'delete' => false]]],
            $this->managementList(),
        );
    }

    public function testATeamWhoseOnlyTaskIsArchivedIsNotOfferedForDeletion(): void
    {
        $team = $this->persistTeam('Core');
        $this->persistTask($team)->archive();
        $this->entityManager()->flush();
        $this->loginAs('alice@example.com', 'Alice');

        self::assertSame(['archive' => true, 'reactivate' => false, 'delete' => false], $this->managementList()[0]['actions']);

        $this->client->jsonRequest('DELETE', '/api/teams/'.$team->getId(), ['confirmed' => true]);
        self::assertResponseStatusCodeSame(409);
    }

    public function testDeletionStopsBeingOfferedOnceATaskReferencesTheTeam(): void
    {
        $this->loginAs('alice@example.com', 'Alice');
        $this->client->jsonRequest('POST', '/api/teams', ['name' => 'Platform']);
        self::assertResponseStatusCodeSame(201);
        $id = $this->responseJson()['id'];

        self::assertSame(['archive' => false, 'reactivate' => false, 'delete' => true], $this->managementList()[0]['actions']);

        $team = $this->entityManager()->find(Team::class, $id);
        self::assertNotNull($team);
        $this->persistTask($team);

        self::assertSame(['archive' => true, 'reactivate' => false, 'delete' => false], $this->managementList()[0]['actions']);
    }

    public function testEveryOfferedActionIsAcceptedAndEveryWithheldOneIsRefused(): void
    {
        $fresh = $this->persistTeam('Alpha');
        $withTasks = $this->persistTeam('Bravo');
        $this->persistTask($withTasks);
        $running = $this->persistTeam('Charlie');
        $this->persistSprint($running);
        $this->persistTask($running);
        $closed = $this->persistTeam('Delta');
        $this->persistSprint($closed)->close();
        $archived = $this->persistTeam('Echo');
        $this->persistSprint($archived)->close();
        $this->persistTask($archived);
        $archived->archive();
        $this->entityManager()->flush();
        $this->loginAs('alice@example.com', 'Alice');

        $list = $this->managementList();
        self::assertSame(
            [$fresh->getId(), $withTasks->getId(), $running->getId(), $closed->getId(), $archived->getId()],
            array_column($list, 'id'),
        );

        // Withheld actions first: a refusal changes nothing.
        foreach ($list as $team) {
            if (!$team['actions']['delete']) {
                $this->client->jsonRequest('DELETE', '/api/teams/'.$team['id'], ['confirmed' => true]);
                self::assertResponseStatusCodeSame(409, \sprintf('DELETE of "%s" is not offered, it must be refused.', $team['name']));
            }
            // Archiving an archived team is idempotent (200): only active teams are checked.
            if (!$team['archived'] && !$team['actions']['archive']) {
                $this->client->request('POST', '/api/teams/'.$team['id'].'/archive');
                self::assertResponseStatusCodeSame(409, \sprintf('Archiving "%s" is not offered, it must be refused.', $team['name']));
            }
        }
        self::assertSame($list, $this->managementList());

        // Then every offered action.
        $offered = 0;
        foreach ($list as $team) {
            if ($team['actions']['delete']) {
                ++$offered;
                $this->client->jsonRequest('DELETE', '/api/teams/'.$team['id'], ['confirmed' => true]);
                self::assertResponseStatusCodeSame(204, \sprintf('DELETE of "%s" is offered, it must be accepted.', $team['name']));
            }
            if ($team['actions']['archive']) {
                ++$offered;
                $this->client->request('POST', '/api/teams/'.$team['id'].'/archive');
                self::assertResponseStatusCodeSame(200, \sprintf('Archiving "%s" is offered, it must be accepted.', $team['name']));
            }
            if ($team['actions']['reactivate']) {
                ++$offered;
                $this->client->request('POST', '/api/teams/'.$team['id'].'/reactivate');
                self::assertResponseStatusCodeSame(200, \sprintf('Reactivating "%s" is offered, it must be accepted.', $team['name']));
            }
        }

        // Alpha delete, Bravo archive (tasks, no sprint), Charlie archive, Delta archive, Echo reactivate.
        self::assertSame(5, $offered);
        self::assertSame(['archive' => false, 'reactivate' => false, 'delete' => true], $list[0]['actions']);
        self::assertSame(['archive' => true, 'reactivate' => false, 'delete' => false], $list[1]['actions']);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return list<array{id: int, name: string, archived: bool, actions: array{archive: bool, reactivate: bool, delete: bool}}>
     */
    private function managementList(): array
    {
        $this->client->request('GET', '/api/teams/management');
        self::assertResponseStatusCodeSame(200);

        /** @var list<array{id: int, name: string, archived: bool, actions: array{archive: bool, reactivate: bool, delete: bool}}> $list */
        $list = $this->responseJson();

        return $list;
    }

    private function assertErrorMessage(): void
    {
        $error = $this->responseJson()['error'] ?? null;
        self::assertIsString($error);
        self::assertNotSame('', trim($error));
    }

    private function loginAs(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $developer = $registration->register($email, $name, self::PASSWORD);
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
        $type = new TaskType('Type '.bin2hex(random_bytes(4)));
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
