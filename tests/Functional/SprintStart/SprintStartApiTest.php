<?php

namespace App\Tests\Functional\SprintStart;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\SprintOccurrenceRepository;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 050: manual start of a sprint, POST /api/teams/{id}/sprints (authenticated). Logic in
 * App\Service\Sprint\SprintStart (one transaction, validations of TASK 049 run again inside it).
 *
 * - Body: same as POST /api/teams/{id}/sprint-start-validation: {"tasks": [{"taskId": int,
 *   "storyPoints": number|null}], "confirmMissingStoryPoints": bool (optional, false)}. Any other
 *   field (e.g. "name") is ignored: the name is generated.
 * - 201 {"id", "number", "name", "team": {"id", "name", "archived"}, "startedAt" (RFC 3339 with
 *   milliseconds, UTC), "endedAt": null, "taskIds": list<int> (the tasks of the sprint, backlog
 *   order)}. name = "Sprint <number> - <team name>", number incremented per team.
 * - Anonymous: 401. Unknown team: 404 {"error"}. Archived team, a task not in the backlog of the
 *   team, no task, or a start refused by the validation (task refused, invalid planned value,
 *   missing story points warning not confirmed): 422 {"error"}. Team with an active sprint:
 *   409 {"error"}. Malformed body: 422. Nothing is written on error.
 */
final class SprintStartApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->register('alice@example.com', 'Alice');
    }

    public function testAnonymousStartIsRejected(): void
    {
        [$team, $type] = $this->newTeam(false);
        $task = $this->persistTask($team, $type, 0, 3.0);

        $this->start($team->getId(), ['tasks' => [['taskId' => $task->getId(), 'storyPoints' => 3]]]);

        self::assertResponseStatusCodeSame(401);
        self::assertSame(0, $this->countSprints($team));
    }

    public function testStartsTheSprint(): void
    {
        [$team, $type] = $this->newTeam(false);
        $first = $this->persistTask($team, $type, 0, 5.0);
        $second = $this->persistTask($team, $type, 1, 3.0);
        $this->loginAs('alice@example.com');

        $before = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $body = $this->start($team->getId(), [
            'name' => 'My own name',
            'tasks' => [
                ['taskId' => $second->getId(), 'storyPoints' => 3],
                ['taskId' => $first->getId(), 'storyPoints' => 2],
            ],
        ]);
        $after = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        self::assertResponseStatusCodeSame(201);
        self::assertIsInt($body['id']);
        self::assertSame(1, $body['number']);
        self::assertSame('Sprint 1 - '.$team->getName(), $body['name']);
        self::assertSame(['id' => $team->getId(), 'name' => $team->getName(), 'archived' => false], $body['team']);
        self::assertNull($body['endedAt']);
        self::assertSame([$first->getId(), $second->getId()], $body['taskIds']);

        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}\+00:00$/', $body['startedAt']);
        $startedAt = new \DateTimeImmutable($body['startedAt']);
        self::assertGreaterThanOrEqual($before->format('Y-m-d H:i:s.v'), $startedAt->format('Y-m-d H:i:s.v'));
        self::assertLessThanOrEqual($after, $startedAt);

        $em = $this->entityManager();
        $sprint = $em->find(Sprint::class, $body['id']);
        self::assertNotNull($sprint);
        self::assertTrue($sprint->isActive());
        self::assertSame('Sprint 1 - '.$team->getName(), $sprint->getName());
        $planned = [];
        foreach ($this->occurrences()->findBySprint($sprint) as $occurrence) {
            $planned[$occurrence->getTask()->getId()] = $occurrence->getPlannedStoryPoints();
        }
        self::assertEquals([$first->getId() => 2.0, $second->getId() => 3.0], $planned);
    }

    public function testTheNumberFollowsTheTeamSequence(): void
    {
        [$team, $type] = $this->newTeam(false);
        $this->persistClosedSprint($team, 1);
        $this->persistClosedSprint($team, 2);
        $task = $this->persistTask($team, $type, 0, 3.0);
        $this->loginAs('alice@example.com');

        $body = $this->start($team->getId(), ['tasks' => [['taskId' => $task->getId(), 'storyPoints' => 3]]]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(3, $body['number']);
        self::assertSame('Sprint 3 - '.$team->getName(), $body['name']);
    }

    public function testNewTasksEnterInToDo(): void
    {
        [$team, $type] = $this->newTeam(false);
        $task = $this->persistTask($team, $type, 0, 3.0);
        $em = $this->entityManager();
        $em->find(Task::class, $task->getId())?->moveToStatus(TaskStatus::InProgress);
        $em->flush();
        $this->loginAs('alice@example.com');

        $this->start($team->getId(), ['tasks' => [['taskId' => $task->getId(), 'storyPoints' => 3]]]);

        self::assertResponseStatusCodeSame(201);
        $em = $this->entityManager();
        $em->clear();
        self::assertSame(TaskStatus::ToDo, $em->find(Task::class, $task->getId())?->getStatus());
    }

    public function testASecondActiveSprintIsRefused(): void
    {
        [$team, $type] = $this->newTeam(false);
        $first = $this->persistTask($team, $type, 0, 3.0);
        $second = $this->persistTask($team, $type, 1, 3.0);
        $this->loginAs('alice@example.com');

        $this->start($team->getId(), ['tasks' => [['taskId' => $first->getId(), 'storyPoints' => 3]]]);
        self::assertResponseStatusCodeSame(201);

        $body = $this->start($team->getId(), ['tasks' => [['taskId' => $second->getId(), 'storyPoints' => 3]]]);
        self::assertArrayHasKey('error', $body);
        self::assertResponseStatusCodeSame(409);
        // TASK 188: machine code translated by the frontend.
        self::assertSame('team_has_active_sprint', $body['code'] ?? null);
        self::assertSame(1, $this->countSprints($team));
    }

    public function testARefusedValidationIsUnprocessable(): void
    {
        [$team, $type] = $this->newTeam(false);
        $estimated = $this->persistTask($team, $type, 0, 3.0);
        $unestimated = $this->persistTask($team, $type, 1, null);
        $this->loginAs('alice@example.com');
        $tasks = [
            ['taskId' => $estimated->getId(), 'storyPoints' => 3],
            ['taskId' => $unestimated->getId(), 'storyPoints' => null],
        ];

        // Missing story points warning not confirmed.
        $body = $this->start($team->getId(), ['tasks' => $tasks]);
        self::assertArrayHasKey('error', $body);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('sprint_start_refused', $body['code'] ?? null);

        // Planned value above the estimate.
        self::assertArrayHasKey('error', $this->start($team->getId(), ['tasks' => [['taskId' => $estimated->getId(), 'storyPoints' => 4]]]));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->countSprints($team));

        $this->start($team->getId(), ['tasks' => $tasks, 'confirmMissingStoryPoints' => true]);
        self::assertResponseStatusCodeSame(201);
    }

    public function testTeamTaskAndBodyErrors(): void
    {
        [$team, $type] = $this->newTeam(false);
        $task = $this->persistTask($team, $type, 0, 3.0);
        [$otherTeam, $otherType] = $this->newTeam(false);
        $foreign = $this->persistTask($otherTeam, $otherType, 0, 3.0);
        $payload = ['tasks' => [['taskId' => $task->getId(), 'storyPoints' => 3]]];
        $this->loginAs('alice@example.com');

        self::assertArrayHasKey('error', $this->start(999999999, $payload));
        self::assertResponseStatusCodeSame(404);

        self::assertArrayHasKey('error', $this->start($team->getId(), ['tasks' => []]));
        self::assertResponseStatusCodeSame(422);

        self::assertArrayHasKey('error', $this->start($team->getId(), ['tasks' => [['taskId' => $foreign->getId(), 'storyPoints' => 3]]]));
        self::assertResponseStatusCodeSame(422);

        $this->start($team->getId(), [...$payload, 'confirmMissingStoryPoints' => 'yes']);
        self::assertResponseStatusCodeSame(422);

        $em = $this->entityManager();
        $em->find(Team::class, $team->getId())?->archive();
        $em->flush();
        self::assertArrayHasKey('error', $this->start($team->getId(), $payload));
        self::assertResponseStatusCodeSame(422);

        self::assertSame(0, $this->countSprints($team));
    }

    public function testTheNameCannotBeChanged(): void
    {
        [$team, $type] = $this->newTeam(false);
        $task = $this->persistTask($team, $type, 0, 3.0);
        $this->loginAs('alice@example.com');
        $body = $this->start($team->getId(), ['tasks' => [['taskId' => $task->getId(), 'storyPoints' => 3]]]);
        self::assertResponseStatusCodeSame(201);

        foreach (['PATCH', 'PUT'] as $method) {
            $this->client->jsonRequest($method, '/api/sprints/'.$body['id'], ['name' => 'Renamed']);
            self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());
        }

        $em = $this->entityManager();
        $em->clear();
        self::assertSame('Sprint 1 - '.$team->getName(), $em->find(Sprint::class, $body['id'])?->getName());
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>
     */
    private function start(?int $teamId, array $payload): array
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$teamId.'/sprints', $payload);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    private function countSprints(Team $team): int
    {
        return $this->entityManager()->getRepository(Sprint::class)->count(['team' => $team->getId()]);
    }

    private function occurrences(): SprintOccurrenceRepository
    {
        /** @var SprintOccurrenceRepository */
        return static::getContainer()->get(SprintOccurrenceRepository::class);
    }

    /**
     * @return array{Team, TaskType}
     */
    private function newTeam(bool $storyPointsRequired): array
    {
        $em = $this->entityManager();
        $team = new Team('Start team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Start type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired($storyPointsRequired);
        $em->persist($team);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return [$team, $type];
    }

    private function persistClosedSprint(Team $team, int $number): void
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        self::assertNotNull($team);
        $sprint = new Sprint($team, $number, 'Sprint '.$number.' - '.$team->getName(), new \DateTimeImmutable('-'.(10 - $number).' days'));
        $sprint->close(new \DateTimeImmutable('-'.(9 - $number).' days'));
        $em->persist($sprint);
        $em->flush();
    }

    private function persistTask(Team $team, TaskType $type, int $position, ?float $storyPoints): Task
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        $type = $em->find(TaskType::class, $type->getId());
        $creator = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        self::assertNotNull($creator);
        $project = new Project('Start project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task('Start task '.$position, $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
        $task->setStoryPoints($storyPoints);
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
