<?php

namespace App\Tests\Functional\SprintClosing;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 054: definitive closing of the sprint, over HTTP.
 *
 * POST /api/teams/{id}/active-sprint/closing (authenticated), the second click on "Terminer
 * sprint": same body as POST /api/teams/{id}/active-sprint/closing-validation ({"tasks":
 * [{"taskId", "doneStoryPoints", "remainingStoryPoints", "comment"?}]}), the server validates
 * again (App\Service\Sprint\SprintClosing, the current developer authors the closing comments).
 * - 200 {"id", "number", "name", "team", "startedAt", "endedAt", "taskIds"} (the closed sprint, as
 *   the start response of TASK 050; dates RFC 3339 with milliseconds in UTC; taskIds in the order
 *   the tasks entered the sprint).
 * - 404 {"error"}: unknown team. 409 {"error"}: no active sprint (never started or already
 *   closed). 422: malformed body, or {"error"}: archived team, a task not in the active sprint,
 *   closing refused by the validation. Anonymous: 401.
 *
 * After the closing: Done tasks cannot be reopened (PUT /api/tasks/{id}/status 409), they are out
 * of the backlog so they cannot enter a later sprint; the other tasks keep their status and can be
 * selected in a later sprint; blocked tasks stay blocked; closing comments can no longer be edited
 * or deleted (PATCH/DELETE /api/comments/{id}: 409 {"error"}, even for their author).
 */
final class SprintClosingApiTest extends WebTestCase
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

    public function testAnonymousIsRejected(): void
    {
        $this->client->jsonRequest('POST', '/api/teams/1/active-sprint/closing', ['tasks' => []]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testClosesTheSprint(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $done = $this->persistTask($team, $type, 'Done', 0, 3.0, TaskStatus::Done);
        $this->persistOccurrence($sprint, $done, 3.0);
        $open = $this->persistTask($team, $type, 'Open', 1, 5.0, TaskStatus::InProgress);
        $this->persistOccurrence($sprint, $open, 5.0);

        $before = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $body = $this->close($team->getId(), [
            ['taskId' => $done->getId(), 'doneStoryPoints' => 3, 'remainingStoryPoints' => null],
            ['taskId' => $open->getId(), 'doneStoryPoints' => 2, 'remainingStoryPoints' => 4, 'comment' => 'Harder than expected'],
        ]);
        $after = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame($sprint->getId(), $body['id']);
        self::assertSame(1, $body['number']);
        self::assertSame($sprint->getName(), $body['name']);
        self::assertSame($team->getId(), $body['team']['id']);
        self::assertSame([$done->getId(), $open->getId()], $body['taskIds']);
        self::assertIsString($body['endedAt']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}\+00:00$/', $body['endedAt']);
        $endedAt = new \DateTimeImmutable($body['endedAt']);
        self::assertGreaterThanOrEqual($before->format('Y-m-d H:i:s.v'), $endedAt->format('Y-m-d H:i:s.v'));
        self::assertLessThanOrEqual($after->format('Y-m-d H:i:s.v'), $endedAt->format('Y-m-d H:i:s.v'));

        $em = $this->entityManager();
        $em->clear();
        $reloaded = $em->find(Sprint::class, $sprint->getId());
        self::assertNotNull($reloaded);
        self::assertFalse($reloaded->isActive());

        // The team has no active sprint anymore: a second closing is refused.
        $this->close($team->getId(), [['taskId' => $done->getId(), 'doneStoryPoints' => 3, 'remainingStoryPoints' => 0]]);
        self::assertResponseStatusCodeSame(409);
        self::assertIsString($this->responseJson()['error']);

        $this->client->jsonRequest('GET', '/api/teams/'.$team->getId().'/active-sprint/closing');
        self::assertResponseStatusCodeSame(409);
    }

    /**
     * TASK 184 (decision §15): a team with an active sprint can be archived, and that sprint can
     * still be read, validated and closed; the archived team then shows up with its sprint in
     * GET /api/sprints/team-options?includeArchived=1 (not without the parameter).
     */
    public function testTheActiveSprintOfAnArchivedTeamCanBeClosed(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $task = $this->persistTask($team, $type, 'Done', 0, 3.0, TaskStatus::Done);
        $this->persistOccurrence($sprint, $task, 3.0);

        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/archive');
        self::assertResponseIsSuccessful();
        self::assertTrue($this->responseJson()['archived']);

        $this->client->request('GET', '/api/sprints/team-options');
        self::assertResponseIsSuccessful();
        self::assertNotContains($team->getId(), array_column($this->responseJson(), 'id'));
        $this->client->request('GET', '/api/sprints/team-options?includeArchived=1');
        self::assertResponseIsSuccessful();
        $options = array_values(array_filter($this->responseJson(), static fn (array $option): bool => $option['id'] === $team->getId()));
        self::assertCount(1, $options);
        self::assertTrue($options[0]['hasActiveSprint']);

        $this->client->jsonRequest('GET', '/api/teams/'.$team->getId().'/active-sprint/closing');
        self::assertResponseIsSuccessful();
        $entries = [['taskId' => $task->getId(), 'doneStoryPoints' => 3, 'remainingStoryPoints' => null]];
        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/active-sprint/closing-validation', ['tasks' => $entries]);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->responseJson()['canClose']);

        $body = $this->close($team->getId(), $entries);

        self::assertResponseIsSuccessful();
        self::assertSame($sprint->getId(), $body['id']);
        self::assertTrue($body['team']['archived']);
        $em = $this->entityManager();
        $em->clear();
        self::assertFalse($em->find(Sprint::class, $sprint->getId())?->isActive());
    }

    public function testErrors(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();

        $this->close(999999999, []);
        self::assertResponseStatusCodeSame(404);
        self::assertIsString($this->responseJson()['error']);

        $this->close($team->getId(), []);
        self::assertResponseStatusCodeSame(409);
        // TASK 188: machine codes translated by the frontend.
        self::assertSame('no_active_sprint', $this->responseJson()['code'] ?? null);

        $sprint = $this->persistSprint($team);
        $task = $this->persistTask($team, $type, 'Changed', 0, 5.0, TaskStatus::InProgress);
        $this->persistOccurrence($sprint, $task, 5.0);
        $outside = $this->persistTask($team, $type, 'Outside', 1, 1.0, TaskStatus::ToDo);

        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/active-sprint/closing', ['tasks' => 'nope']);
        self::assertResponseStatusCodeSame(422);

        $this->close($team->getId(), [['taskId' => $outside->getId(), 'doneStoryPoints' => 0, 'remainingStoryPoints' => 1]]);
        self::assertResponseStatusCodeSame(422);
        self::assertIsString($this->responseJson()['error']);
        self::assertSame('task_not_in_sprint', $this->responseJson()['code'] ?? null);

        // Modified story points without comment: refused, nothing written.
        $this->close($team->getId(), [['taskId' => $task->getId(), 'doneStoryPoints' => 4, 'remainingStoryPoints' => 3]]);
        self::assertResponseStatusCodeSame(422);
        self::assertIsString($this->responseJson()['error']);
        self::assertSame('sprint_closing_refused', $this->responseJson()['code'] ?? null);

        $em = $this->entityManager();
        $em->clear();
        self::assertTrue($em->find(Sprint::class, $sprint->getId())?->isActive());
    }

    public function testTasksAfterTheClosing(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $done = $this->persistTask($team, $type, 'Done', 0, 3.0, TaskStatus::Done);
        $this->persistOccurrence($sprint, $done, 3.0);
        $open = $this->persistTask($team, $type, 'Open', 1, 5.0, TaskStatus::InProgress);
        $this->persistOccurrence($sprint, $open, 5.0);
        $blocked = $this->persistTask($team, $type, 'Blocked', 2, 2.0, TaskStatus::InProgress);
        $this->persistOccurrence($sprint, $blocked, 2.0);
        $this->client->jsonRequest('POST', '/api/tasks/'.$blocked->getId().'/block', ['comment' => 'Waiting']);
        self::assertResponseIsSuccessful();

        $this->close($team->getId(), [
            ['taskId' => $done->getId(), 'doneStoryPoints' => 3, 'remainingStoryPoints' => 0],
            ['taskId' => $open->getId(), 'doneStoryPoints' => 1, 'remainingStoryPoints' => 4, 'comment' => 'Partly done'],
            ['taskId' => $blocked->getId(), 'doneStoryPoints' => 0, 'remainingStoryPoints' => 2, 'comment' => 'Blocked'],
        ]);
        self::assertResponseIsSuccessful();

        // Statuses kept, blockage kept.
        $this->client->jsonRequest('GET', '/api/tasks/'.$done->getId());
        self::assertSame('done', $this->responseJson()['status']);
        $this->client->jsonRequest('GET', '/api/tasks/'.$open->getId());
        self::assertSame('in_progress', $this->responseJson()['status']);
        $this->client->jsonRequest('GET', '/api/tasks/'.$blocked->getId());
        $blockedJson = $this->responseJson();
        self::assertSame('in_progress', $blockedJson['status']);
        self::assertTrue($blockedJson['blocked']);

        // A Done task can no longer be reopened.
        $this->client->jsonRequest('PUT', '/api/tasks/'.$done->getId().'/status', ['status' => 'in_progress']);
        self::assertResponseStatusCodeSame(409);

        // A Done task cannot enter the next sprint; the others can.
        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/sprints', ['tasks' => [['taskId' => $done->getId(), 'storyPoints' => 3]]]);
        self::assertResponseStatusCodeSame(422);
        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/sprints', ['tasks' => [['taskId' => $open->getId(), 'storyPoints' => 4]]]);
        self::assertResponseStatusCodeSame(201);
        $next = $this->responseJson();
        self::assertSame(2, $next['number']);
        self::assertSame([$open->getId()], $next['taskIds']);
        $this->client->jsonRequest('GET', '/api/tasks/'.$open->getId());
        self::assertSame('in_progress', $this->responseJson()['status']);

        // The closed sprint keeps its closing data.
        $em = $this->entityManager();
        $em->clear();
        $closed = $em->find(Sprint::class, $sprint->getId());
        self::assertNotNull($closed);
        self::assertFalse($closed->isActive());
        $occurrence = $em->getRepository(SprintOccurrence::class)->findOneBy(['sprint' => $closed, 'task' => $open->getId()]);
        self::assertNotNull($occurrence);
        self::assertSame(TaskStatus::InProgress, $occurrence->getStatusAtEnd());
        self::assertSame(1.0, $occurrence->getDoneStoryPoints());
        self::assertSame(4.0, $occurrence->getRevisedRemainingStoryPoints());
    }

    public function testClosingCommentsCannotBeChanged(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $task = $this->persistTask($team, $type, 'Changed', 0, 5.0, TaskStatus::InProgress);
        $this->persistOccurrence($sprint, $task, 5.0);

        $this->close($team->getId(), [['taskId' => $task->getId(), 'doneStoryPoints' => 2, 'remainingStoryPoints' => 4, 'comment' => 'Bigger']]);
        self::assertResponseIsSuccessful();

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId().'/closing-comments');
        self::assertResponseIsSuccessful();
        $comment = $this->responseJson()['items'][0]['comment'];
        self::assertSame($this->alice->getId(), $comment['author']['id']);

        $document = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Rewritten']]]]];
        $this->client->jsonRequest('PATCH', '/api/comments/'.$comment['id'], ['content' => $document]);
        self::assertResponseStatusCodeSame(409);
        self::assertIsString($this->responseJson()['error']);

        $this->client->jsonRequest('DELETE', '/api/comments/'.$comment['id']);
        self::assertResponseStatusCodeSame(409);
        self::assertIsString($this->responseJson()['error']);

        $this->client->jsonRequest('GET', '/api/tasks/'.$task->getId().'/comments');
        $comments = $this->responseJson();
        self::assertCount(1, $comments);
        self::assertSame($comment['content'], $comments[0]['content']);
    }

    /**
     * @param list<array<string, mixed>> $tasks
     *
     * @return array<mixed>
     */
    private function close(?int $teamId, array $tasks): array
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$teamId.'/active-sprint/closing', ['tasks' => $tasks, 'confirmed' => true]);

        return $this->responseJson();
    }

    /**
     * @return array{Team, TaskType}
     */
    private function newTeam(): array
    {
        $em = $this->entityManager();
        $team = new Team('Closing team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Closing type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired(false);
        $em->persist($team);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return [$team, $type];
    }

    private function persistSprint(Team $team): Sprint
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        self::assertNotNull($team);
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$team->getName(), new \DateTimeImmutable('-3 days'));
        $em->persist($sprint);
        $em->flush();

        return $sprint;
    }

    private function persistOccurrence(Sprint $sprint, Task $task, ?float $planned): void
    {
        $em = $this->entityManager();
        $sprint = $em->find(Sprint::class, $sprint->getId());
        $task = $em->find(Task::class, $task->getId());
        self::assertNotNull($sprint);
        self::assertNotNull($task);
        $em->persist(SprintOccurrence::planned($sprint, $task, $planned));
        $em->flush();
    }

    private function persistTask(Team $team, TaskType $type, string $title, int $position, ?float $storyPoints, TaskStatus $status): Task
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        $type = $em->find(TaskType::class, $type->getId());
        $creator = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        self::assertNotNull($creator);
        $project = new Project('Closing project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task($title, $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
        $task->setStoryPoints($storyPoints);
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
