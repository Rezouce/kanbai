<?php

namespace App\Tests\Functional\SprintTaskSelection;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use App\Tests\Functional\TaskViewComparisonTrait;

/**
 * TASK 045: POST /api/teams/{id}/sprint-selection {"boundTaskId"}, any authenticated developer
 * (App\Service\Sprint\SprintTaskSelection behind it). Read only.
 *
 * - 200 {"team": {"id", "name", "archived"}, "items": [...]}: the selected tasks in backlog
 *   order, each the task JSON of GET /api/tasks/{id} (App\Service\Task\TaskViewFactory).
 * - Anonymous: 401. Unknown team: 404 {"error"}. Archived team: 422 {"error"}. Team with an
 *   active sprint: 409 {"error"}.
 * - Missing / non-integer boundTaskId: 422. Bound not in the backlog (unknown, other team, Done,
 *   archived) or nothing selected: 422 {"error"}.
 */
final class SprintTaskSelectionApiTest extends WebTestCase
{
    use TaskViewComparisonTrait;

    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
    }

    public function testAnonymousSelectionIsRejected(): void
    {
        [$team, $ready] = $this->newTeam();
        $task = $this->persistTask($team, $ready, 0);

        $this->select($team->getId(), ['boundTaskId' => $task->getId()]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheSelectedTasksAreReturnedInBacklogOrder(): void
    {
        [$team, $ready, $notReady] = $this->newTeam();
        $tasks = [];
        foreach ([true, true, true, false, true, false] as $position => $isReady) {
            $tasks[] = $this->persistTask($team, $isReady ? $ready : $notReady, $position);
        }
        $this->loginAs('bob@example.com');

        // TASK 121: the bound must be Ready for work, the 5th task (ready, below the not-ready 4th).
        $body = $this->select($team->getId(), ['boundTaskId' => $tasks[4]->getId()]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $team->getId(), 'name' => $team->getName(), 'archived' => false], $body['team']);
        self::assertSame(
            [$tasks[0]->getId(), $tasks[1]->getId(), $tasks[2]->getId()],
            array_map(static fn (array $item): int => $item['id'], $body['items']),
        );
    }

    /**
     * TASK 099: a Done task above the bound is skipped, it neither stops the selection nor is
     * selected; the first task not Ready for work stops it.
     */
    public function testDoneTasksAreSkippedAndTheFirstNotReadyTaskStopsTheSelection(): void
    {
        [$team, $ready, $notReady] = $this->newTeam();
        $first = $this->persistTask($team, $ready, 0);
        $this->persistTask($team, $ready, 1, TaskStatus::Done);
        $this->persistTask($team, $notReady, 2, TaskStatus::Done);
        $third = $this->persistTask($team, $ready, 3);
        $this->persistTask($team, $notReady, 4);
        $bound = $this->persistTask($team, $ready, 5);
        $this->loginAs('bob@example.com');

        $body = $this->select($team->getId(), ['boundTaskId' => $third->getId()]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            [$first->getId(), $third->getId()],
            array_map(static fn (array $item): int => $item['id'], $body['items']),
        );

        $body = $this->select($team->getId(), ['boundTaskId' => $bound->getId()]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            [$first->getId(), $third->getId()],
            array_map(static fn (array $item): int => $item['id'], $body['items']),
        );
    }

    public function testAnItemIsTheTaskJson(): void
    {
        [$team, $ready] = $this->newTeam();
        $task = $this->persistTask($team, $ready, 0);
        $this->loginAs('bob@example.com');

        $item = $this->select($team->getId(), ['boundTaskId' => $task->getId()])['items'][0];

        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);
        self::assertTaskViewSameAsDetail($item, $this->responseJson());
        self::assertTrue($item['readyForWork']);
    }

    public function testAnEmptySelectionIsRefused(): void
    {
        [$team, $ready, $notReady] = $this->newTeam();
        $this->persistTask($team, $notReady, 0);
        $bound = $this->persistTask($team, $ready, 1);
        $this->loginAs('bob@example.com');

        $body = $this->select($team->getId(), ['boundTaskId' => $bound->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $body);
    }

    public function testADoneBoundIsRefused(): void
    {
        [$team, $ready] = $this->newTeam();
        $this->persistTask($team, $ready, 0);
        $done = $this->persistTask($team, $ready, 1, TaskStatus::Done);
        $this->loginAs('bob@example.com');

        $body = $this->select($team->getId(), ['boundTaskId' => $done->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $body);
    }

    public function testABoundOfAnotherTeamIsRefused(): void
    {
        [$team, $ready] = $this->newTeam();
        [$other, $otherReady] = $this->newTeam();
        $this->persistTask($team, $ready, 0);
        $foreign = $this->persistTask($other, $otherReady, 0);
        $this->loginAs('bob@example.com');

        $body = $this->select($team->getId(), ['boundTaskId' => $foreign->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $body);
    }

    public function testAMissingBoundIsRefused(): void
    {
        [$team] = $this->newTeam();
        $this->loginAs('bob@example.com');

        $this->select($team->getId(), []);
        self::assertResponseStatusCodeSame(422);

        $this->select($team->getId(), ['boundTaskId' => '12']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAnUnknownTeamReturns404(): void
    {
        $this->loginAs('bob@example.com');

        $body = $this->select(999999999, ['boundTaskId' => 1]);

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $body);
    }

    public function testAnArchivedTeamIsRefused(): void
    {
        [$team, $ready] = $this->newTeam();
        $task = $this->persistTask($team, $ready, 0);
        $team->archive();
        $this->entityManager()->flush();
        $this->loginAs('bob@example.com');

        $body = $this->select($team->getId(), ['boundTaskId' => $task->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $body);
    }

    public function testATeamWithAnActiveSprintIsRefused(): void
    {
        [$team, $ready] = $this->newTeam();
        $task = $this->persistTask($team, $ready, 0);
        $this->entityManager()->persist(new Sprint($team, 1, 'Sprint 1 - '.$team->getName(), new \DateTimeImmutable('-1 day')));
        $this->entityManager()->flush();
        $this->loginAs('bob@example.com');

        $body = $this->select($team->getId(), ['boundTaskId' => $task->getId()]);

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $body);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>
     */
    private function select(int $teamId, array $payload): array
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$teamId.'/sprint-selection', $payload);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    /**
     * A team with a type always Ready for work and a type never ready (one approval required).
     *
     * @return array{Team, TaskType, TaskType}
     */
    private function newTeam(): array
    {
        $team = new Team('Selection team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $this->entityManager()->persist($team);

        return [$team, $this->newType($team, 0), $this->newType($team, 1)];
    }

    private function newType(Team $team, int $requiredApprovals): TaskType
    {
        $em = $this->entityManager();
        $type = new TaskType('Selection type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return $type;
    }

    private function persistTask(Team $team, TaskType $type, int $position, TaskStatus $status = TaskStatus::ToDo): Task
    {
        $em = $this->entityManager();
        $project = new Project('Selection project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $creator = $em->find(Developer::class, $this->alice->getId());
        $task = new Task('Selection task '.$position, $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
        $task->moveToStatus($status);
        $em->persist($project);
        $em->persist($task);
        $em->flush();

        return $task;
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
