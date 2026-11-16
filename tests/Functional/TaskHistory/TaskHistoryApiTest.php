<?php

namespace App\Tests\Functional\TaskHistory;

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
use App\Service\Sprint\SprintClosing;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 056: history of a task, over HTTP (authenticated, read only; logic in
 * App\Service\Task\TaskHistory, blockage/participation overlap in App\Domain\Sprint\ParticipationPeriod).
 *
 * GET /api/tasks/{id}/history
 * - 200 {"task": task JSON (TaskViewFactory, current state), "archive": null or {"archivedAt",
 *   "archivedBy": developer summary or null, "comment"} (as in GET /api/sprints/{id}),
 *   "sprints": [...], "blockages": [...]}.
 * - "sprints": every sprint the task took part in (closed and active), in sprint chronological
 *   order (startedAt ASC, then id), each
 *   {"sprint": {"id", "number", "name", "team": team JSON, "startedAt", "endedAt" (null while active)},
 *    "occurrence": same JSON as the items of GET /api/sprints/{id} (12 keys: the data of this
 *      participation, never the current task),
 *    "closingComment": comment JSON (TASK 053) or null,
 *    "blockages": the blockages of the task overlapping the participation (from the occurrence
 *      addedAt to the sprint endedAt, still running while active; ParticipationPeriod), blockage JSON}.
 * - "blockages": every blockage of the task (blocking/unblocking events), blockedAt ASC then id:
 *   {"id", "comment", "blockedAt", "blockedBy": developer summary, "unblockedAt" (null while
 *   blocked), "unblockedBy": developer summary or null}.
 * - Archived tasks keep their history. Dates RFC 3339 with milliseconds in UTC.
 * - 404 {"error"}: unknown task. Anonymous: 401.
 */
final class TaskHistoryApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';
    private const string DATE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}\+00:00$/';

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
        $this->client->jsonRequest('GET', '/api/tasks/1/history');

        self::assertResponseStatusCodeSame(401);
    }

    public function testUnknownTask(): void
    {
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('GET', '/api/tasks/999999999/history');

        self::assertResponseStatusCodeSame(404);
        self::assertIsString($this->responseJson()['error']);
    }

    public function testTaskWithoutSprintNorBlockage(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $task = $this->persistTask($team, $type, 'Fresh task', 3.0, TaskStatus::ToDo);

        $this->client->jsonRequest('GET', '/api/tasks/'.$task->getId().'/history');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $body = $this->responseJson();
        self::assertSame(['task', 'archive', 'sprints', 'blockages'], array_keys($body));
        self::assertSame($task->getId(), $body['task']['id']);
        self::assertSame('Fresh task', $body['task']['title']);
        self::assertNull($body['archive']);
        self::assertSame([], $body['sprints']);
        self::assertSame([], $body['blockages']);
    }

    public function testListsEverySprintWithTheDataOfEachParticipation(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $task = $this->persistTask($team, $type, 'Long task', 5.0, TaskStatus::InProgress);

        $first = $this->persistSprint($team, 1, '-20 days');
        $this->persistPlanned($first, $task, 5.0);
        $this->close($team, [(int) $task->getId() => ['done' => 1.0, 'remaining' => 3.0, 'comment' => 'Re-estimated']]);

        // TASK 159: the closing carries the revised remaining points (3) over to the task.
        $second = $this->persistSprint($team, 2, '-10 days');
        $this->persistPlanned($second, $task, 2.0);
        $this->close($team, [(int) $task->getId() => ['done' => 2.0, 'remaining' => 1.0]]);

        $active = $this->persistSprint($team, 3, '-1 day');
        $this->persistAdded($active, $task);

        // Later changes of the task never change the data of a participation.
        $this->updateTask($task, static function (Task $t): void {
            $t->setStoryPoints(13.0);
            $t->moveToStatus(TaskStatus::ToDo);
        });

        $this->client->jsonRequest('GET', '/api/tasks/'.$task->getId().'/history');

        self::assertResponseIsSuccessful();
        $body = $this->responseJson();
        self::assertSame('todo', $body['task']['status']);
        self::assertEquals(13.0, $body['task']['storyPoints']);
        self::assertSame(
            [$first->getId(), $second->getId(), $active->getId()],
            array_map(static fn (array $entry): int => $entry['sprint']['id'], $body['sprints']),
        );
        foreach ($body['sprints'] as $entry) {
            self::assertSame(['sprint', 'occurrence', 'closingComment', 'blockages'], array_keys($entry));
            self::assertSame(['id', 'number', 'name', 'team', 'startedAt', 'endedAt'], array_keys($entry['sprint']));
            self::assertSame(
                ['id', 'addedAfterStart', 'addedAt', 'statusAtStart', 'statusAtEnd', 'plannedStoryPoints', 'initialTotalStoryPoints', 'expectedStatus', 'typeAtEntry', 'doneStoryPoints', 'revisedRemainingStoryPoints', 'revisedTotalStoryPoints'],
                array_keys($entry['occurrence']),
            );
            self::assertSame($team->getId(), $entry['sprint']['team']['id']);
            self::assertMatchesRegularExpression(self::DATE, $entry['sprint']['startedAt']);
            self::assertSame([], $entry['blockages']);
        }

        [$one, $two, $three] = $body['sprints'];
        self::assertSame(1, $one['sprint']['number']);
        self::assertSame($first->getName(), $one['sprint']['name']);
        self::assertMatchesRegularExpression(self::DATE, $one['sprint']['endedAt']);
        self::assertFalse($one['occurrence']['addedAfterStart']);
        self::assertSame('in_progress', $one['occurrence']['statusAtStart']);
        self::assertSame('in_progress', $one['occurrence']['statusAtEnd']);
        self::assertEquals(5.0, $one['occurrence']['plannedStoryPoints']);
        self::assertEquals(5.0, $one['occurrence']['initialTotalStoryPoints']);
        self::assertEquals(1.0, $one['occurrence']['doneStoryPoints']);
        self::assertEquals(3.0, $one['occurrence']['revisedRemainingStoryPoints']);
        self::assertEquals(4.0, $one['occurrence']['revisedTotalStoryPoints']);
        self::assertSame(['id' => $type->getId(), 'name' => $type->getName()], $one['occurrence']['typeAtEntry']);
        self::assertNotNull($one['closingComment']);
        self::assertSame(self::document('Re-estimated'), $one['closingComment']['content']);
        self::assertSame($this->alice->getId(), $one['closingComment']['author']['id']);
        self::assertSame($one['occurrence']['id'], $one['closingComment']['sprintOccurrence']['id']);

        self::assertSame(2, $two['sprint']['number']);
        self::assertEquals(2.0, $two['occurrence']['plannedStoryPoints']);
        self::assertEquals(3.0, $two['occurrence']['initialTotalStoryPoints']);
        self::assertEquals(2.0, $two['occurrence']['doneStoryPoints']);
        self::assertEquals(1.0, $two['occurrence']['revisedRemainingStoryPoints']);
        self::assertEquals(3.0, $two['occurrence']['revisedTotalStoryPoints']);
        self::assertNull($two['closingComment']);

        self::assertSame(3, $three['sprint']['number']);
        self::assertNull($three['sprint']['endedAt']);
        self::assertTrue($three['occurrence']['addedAfterStart']);
        // TASK 122: status of the task when it was added (In progress); the later move to To do is ignored.
        self::assertSame('in_progress', $three['occurrence']['statusAtStart']);
        self::assertNull($three['occurrence']['statusAtEnd']);
        self::assertSame('not_planned', $three['occurrence']['expectedStatus']);
        // TASK 159: remaining points of sprint 2 carried over to the task.
        self::assertEquals(1.0, $three['occurrence']['initialTotalStoryPoints']);
        self::assertNull($three['occurrence']['doneStoryPoints']);
        self::assertNull($three['closingComment']);
    }

    public function testBlockingAndUnblockingEventsStayConsultable(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $task = $this->persistTask($team, $type, 'Blocked task', 3.0, TaskStatus::InProgress);

        $this->updateTask($task, fn (Task $t) => $t->block($this->managedAlice(), 'Before the sprint'));
        $this->updateTask($task, fn (Task $t) => $t->unblock($this->managedAlice()));

        $sprint = $this->persistSprint($team, 1, '-10 days');
        $this->persistPlanned($sprint, $task, 3.0);
        $this->updateTask($task, fn (Task $t) => $t->block($this->managedAlice(), 'Waiting for the API'));
        $this->updateTask($task, fn (Task $t) => $t->unblock($this->managedAlice()));
        $this->close($team, [(int) $task->getId() => ['done' => 1.0, 'remaining' => 2.0, 'comment' => 'Slowed by the blockage']]);

        $this->updateTask($task, fn (Task $t) => $t->block($this->managedAlice(), 'After the sprint'));

        $this->client->jsonRequest('GET', '/api/tasks/'.$task->getId().'/history');

        self::assertResponseIsSuccessful();
        $body = $this->responseJson();
        self::assertSame(
            ['Before the sprint', 'Waiting for the API', 'After the sprint'],
            array_column($body['blockages'], 'comment'),
        );
        foreach ($body['blockages'] as $blockage) {
            self::assertSame(['id', 'comment', 'blockedAt', 'blockedBy', 'unblockedAt', 'unblockedBy'], array_keys($blockage));
            self::assertIsInt($blockage['id']);
            self::assertMatchesRegularExpression(self::DATE, $blockage['blockedAt']);
            self::assertSame($this->alice->getId(), $blockage['blockedBy']['id']);
        }
        [$before, $during, $after] = $body['blockages'];
        self::assertMatchesRegularExpression(self::DATE, $during['unblockedAt']);
        self::assertSame($this->alice->getId(), $during['unblockedBy']['id']);
        self::assertNull($after['unblockedAt']);
        self::assertNull($after['unblockedBy']);

        self::assertCount(1, $body['sprints']);
        self::assertSame([$during], $body['sprints'][0]['blockages']);
        self::assertNotContains($before['id'], array_column($body['sprints'][0]['blockages'], 'id'));
        self::assertNotContains($after['id'], array_column($body['sprints'][0]['blockages'], 'id'));
    }

    public function testAStillActiveBlockageBelongsToTheRunningSprint(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $task = $this->persistTask($team, $type, 'Blocked now', 3.0, TaskStatus::InProgress);
        $sprint = $this->persistSprint($team, 1, '-2 days');
        $this->persistPlanned($sprint, $task, 3.0);
        $this->updateTask($task, fn (Task $t) => $t->block($this->managedAlice(), 'Still blocked'));

        $this->client->jsonRequest('GET', '/api/tasks/'.$task->getId().'/history');

        self::assertResponseIsSuccessful();
        $body = $this->responseJson();
        self::assertTrue($body['task']['blocked']);
        self::assertCount(1, $body['blockages']);
        self::assertSame([$body['blockages'][0]], $body['sprints'][0]['blockages']);
    }

    public function testAnArchivedTaskKeepsItsHistory(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $task = $this->persistTask($team, $type, 'Abandoned', 3.0, TaskStatus::InProgress);
        $sprint = $this->persistSprint($team, 1, '-10 days');
        $this->persistPlanned($sprint, $task, 3.0);
        $this->updateTask($task, fn (Task $t) => $t->block($this->managedAlice(), 'Waiting'));
        $this->updateTask($task, fn (Task $t) => $t->unblock($this->managedAlice()));
        $this->close($team, [(int) $task->getId() => ['done' => 1.0, 'remaining' => 1.0, 'comment' => 'Scope reduced']]);

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$task->getId(), ['comment' => 'Not needed anymore', 'confirmed' => true]);
        self::assertResponseIsSuccessful();

        $this->client->jsonRequest('GET', '/api/tasks/'.$task->getId().'/history');

        self::assertResponseIsSuccessful();
        $body = $this->responseJson();
        self::assertSame($task->getId(), $body['task']['id']);
        self::assertSame(['archivedAt', 'archivedBy', 'comment'], array_keys($body['archive']));
        self::assertMatchesRegularExpression(self::DATE, $body['archive']['archivedAt']);
        self::assertSame($this->alice->getId(), $body['archive']['archivedBy']['id']);
        self::assertSame('Not needed anymore', $body['archive']['comment']);
        self::assertCount(1, $body['sprints']);
        self::assertSame($sprint->getId(), $body['sprints'][0]['sprint']['id']);
        self::assertEquals(1.0, $body['sprints'][0]['occurrence']['doneStoryPoints']);
        self::assertSame(self::document('Scope reduced'), $body['sprints'][0]['closingComment']['content']);
        self::assertSame(['Waiting'], array_column($body['blockages'], 'comment'));
        self::assertCount(1, $body['sprints'][0]['blockages']);
    }

    public function testTheHistoryOfAnotherTaskIsNotMixedIn(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $task = $this->persistTask($team, $type, 'Mine', 3.0, TaskStatus::InProgress);
        $other = $this->persistTask($team, $type, 'Other', 2.0, TaskStatus::InProgress);
        $sprint = $this->persistSprint($team, 1, '-10 days');
        $this->persistPlanned($sprint, $other, 2.0);
        $this->updateTask($other, fn (Task $t) => $t->block($this->managedAlice(), 'Other blockage'));

        $this->client->jsonRequest('GET', '/api/tasks/'.$task->getId().'/history');

        self::assertResponseIsSuccessful();
        $body = $this->responseJson();
        self::assertSame([], $body['sprints']);
        self::assertSame([], $body['blockages']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }

    /**
     * @param array<int, array{done: ?float, remaining: ?float, comment?: ?string}> $entries
     */
    private function close(Team $team, array $entries): void
    {
        /** @var SprintClosing $closing */
        $closing = static::getContainer()->get('test.'.SprintClosing::class);
        $closing->close((int) $team->getId(), $entries, $this->managedAlice());
        $this->entityManager()->clear();
    }

    private function updateTask(Task $task, callable $change): void
    {
        $em = $this->entityManager();
        $managed = $em->find(Task::class, $task->getId());
        self::assertNotNull($managed);
        $change($managed);
        $em->flush();
        $em->clear();
    }

    private function managedAlice(): Developer
    {
        $alice = $this->entityManager()->find(Developer::class, $this->alice->getId());
        self::assertNotNull($alice);

        return $alice;
    }

    /**
     * @return array{Team, TaskType}
     */
    private function newTeam(): array
    {
        $em = $this->entityManager();
        $team = new Team('History team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('History type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired(false);
        $em->persist($team);
        $em->persist($type);
        $em->persist($association);
        $em->flush();
        $em->clear();

        return [$team, $type];
    }

    private function persistSprint(Team $team, int $number, string $startedAt): Sprint
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        self::assertNotNull($team);
        $sprint = new Sprint($team, $number, 'Sprint '.$number.' - '.$team->getName(), new \DateTimeImmutable($startedAt));
        $em->persist($sprint);
        $em->flush();
        $em->clear();

        return $sprint;
    }

    private function persistPlanned(Sprint $sprint, Task $task, ?float $planned): void
    {
        $em = $this->entityManager();
        $sprint = $em->find(Sprint::class, $sprint->getId());
        $task = $em->find(Task::class, $task->getId());
        self::assertNotNull($sprint);
        self::assertNotNull($task);
        $em->persist(SprintOccurrence::planned($sprint, $task, $planned));
        $em->flush();
        $em->clear();
    }

    private function persistAdded(Sprint $sprint, Task $task): void
    {
        $em = $this->entityManager();
        $sprint = $em->find(Sprint::class, $sprint->getId());
        $task = $em->find(Task::class, $task->getId());
        self::assertNotNull($sprint);
        self::assertNotNull($task);
        $em->persist(SprintOccurrence::addedDuringSprint($sprint, $task));
        $em->flush();
        $em->clear();
    }

    private function persistTask(Team $team, TaskType $type, string $title, ?float $storyPoints, TaskStatus $status): Task
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        $type = $em->find(TaskType::class, $type->getId());
        $creator = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        self::assertNotNull($creator);
        $project = new Project('History project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task($title, $project, $team, $type, $creator);
        $task->setBacklogPosition(0);
        $task->setStoryPoints($storyPoints);
        $task->moveToStatus($status);
        $em->persist($project);
        $em->persist($task);
        $em->flush();
        $em->clear();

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
