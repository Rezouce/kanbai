<?php

namespace App\Tests\Functional\ClosedSprintConsultation;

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
 * TASK 055: consultation of the closed sprints, over HTTP (authenticated, read only; logic in
 * App\Service\Sprint\ClosedSprintConsultation).
 *
 * GET /api/teams/{id}/closed-sprints
 * - 200 {"team": team JSON, "sprints": [{"id", "number", "name", "startedAt", "endedAt"}]}: every
 *   closed sprint of the team (no limit, the active sprint excluded), most recently closed first
 *   (endedAt DESC, then id DESC). Archived teams included. 404 {"error"}: unknown team.
 *
 * GET /api/sprints/{id}
 * - 200 {"id", "number", "name", "team": team JSON, "startedAt", "endedAt", "items": [...]}, items
 *   in the order the tasks entered the sprint, each:
 *   {"task": task JSON (TaskViewFactory, current state of the task, archived tasks included),
 *    "atClosing": {"title", "project": {"id", "name"}, "assignees": [developer summary]}: the title,
 *      project and assignees (in order) frozen when the sprint was closed (TASK 193; the current ones
 *      of the task for an occurrence closed without frozen values),
 *    "archive": null, or {"archivedAt", "archivedBy": developer summary or null, "comment"} when the
 *      task is archived (TASK 034 data, exposed here),
 *    "occurrence": {"id", "addedAfterStart", "addedAt", "statusAtStart", "statusAtEnd",
 *      "plannedStoryPoints", "initialTotalStoryPoints", "expectedStatus", "typeAtEntry": {"id",
 *      "name"}, "doneStoryPoints", "revisedRemainingStoryPoints", "revisedTotalStoryPoints"
 *      (SprintClosingRule::revisedTotal())} (the data of this participation, never the current
 *      task),
 *    "closingComment": comment JSON (TASK 053) or null}.
 *   Dates RFC 3339 with milliseconds in UTC.
 * - 404 {"error"}: unknown sprint. 409 {"error"}: the sprint is still active.
 * - No route reopens a sprint: POST/PUT/PATCH/DELETE /api/sprints/{id} -> 405, the sprint stays
 *   closed.
 * Anonymous: 401.
 */
final class ClosedSprintConsultationApiTest extends WebTestCase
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
        $this->client->jsonRequest('GET', '/api/sprints/1');
        self::assertResponseStatusCodeSame(401);

        $this->client->jsonRequest('GET', '/api/teams/1/closed-sprints');
        self::assertResponseStatusCodeSame(401);
    }

    public function testListsTheClosedSprintsOfTheTeam(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $first = $this->closedSprint($team, $type, 1, '-20 days');
        $second = $this->closedSprint($team, $type, 2, '-10 days');
        $active = $this->persistSprint($team, 3, '-2 days');
        [$otherTeam, $otherType] = $this->newTeam();
        $this->closedSprint($otherTeam, $otherType, 1, '-5 days');

        $this->client->jsonRequest('GET', '/api/teams/'.$team->getId().'/closed-sprints');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $body = $this->responseJson();
        self::assertSame($team->getId(), $body['team']['id']);
        self::assertSame([$second->getId(), $first->getId()], array_column($body['sprints'], 'id'));
        self::assertNotContains($active->getId(), array_column($body['sprints'], 'id'));
        $sprint = $body['sprints'][0];
        self::assertSame(['id', 'number', 'name', 'startedAt', 'endedAt'], array_keys($sprint));
        self::assertSame(2, $sprint['number']);
        self::assertSame($second->getName(), $sprint['name']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}\+00:00$/', $sprint['startedAt']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}\+00:00$/', $sprint['endedAt']);
    }

    public function testListOfATeamWithoutClosedSprint(): void
    {
        $this->loginAs('alice@example.com');
        [$team] = $this->newTeam();
        $this->persistSprint($team, 1, '-1 day');

        $this->client->jsonRequest('GET', '/api/teams/'.$team->getId().'/closed-sprints');

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->responseJson()['sprints']);
    }

    public function testListOfAnArchivedTeam(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->closedSprint($team, $type, 1, '-3 days');
        $em = $this->entityManager();
        $managed = $em->find(Team::class, $team->getId());
        self::assertNotNull($managed);
        $managed->archive();
        $em->flush();
        $em->clear();

        $this->client->jsonRequest('GET', '/api/teams/'.$team->getId().'/closed-sprints');

        self::assertResponseIsSuccessful();
        self::assertSame([$sprint->getId()], array_column($this->responseJson()['sprints'], 'id'));
    }

    public function testListOfAnUnknownTeam(): void
    {
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('GET', '/api/teams/999999999/closed-sprints');

        self::assertResponseStatusCodeSame(404);
        self::assertIsString($this->responseJson()['error']);
    }

    public function testShowsAClosedSprintWithItsTasksAndClosingData(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, 1, '-10 days');
        $done = $this->persistTask($team, $type, 'Done task', 0, 3.0, TaskStatus::Done);
        $this->persistPlanned($sprint, $done, 3.0);
        $open = $this->persistTask($team, $type, 'Open task', 1, 5.0, TaskStatus::InProgress);
        $this->persistPlanned($sprint, $open, 4.0);
        $added = $this->persistTask($team, $type, 'Added task', 2, 2.0, TaskStatus::ToDo);
        $this->persistAdded($sprint, $added);

        $this->close($team, [
            (int) $done->getId() => ['done' => 3.0, 'remaining' => null],
            (int) $open->getId() => ['done' => 2.0, 'remaining' => 4.0, 'comment' => 'Harder than expected'],
            (int) $added->getId() => ['done' => 0.0, 'remaining' => 2.0],
        ]);

        // Later changes of the task never change the data of the participation.
        $em = $this->entityManager();
        $managed = $em->find(Task::class, $open->getId());
        self::assertNotNull($managed);
        $managed->setStoryPoints(13.0);
        $managed->moveToStatus(TaskStatus::ToDo);
        $em->flush();
        $em->clear();

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId());

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $body = $this->responseJson();
        self::assertSame(['id', 'number', 'name', 'team', 'startedAt', 'endedAt', 'types', 'items'], array_keys($body));
        self::assertSame($sprint->getId(), $body['id']);
        self::assertSame(1, $body['number']);
        self::assertSame($sprint->getName(), $body['name']);
        self::assertSame($team->getId(), $body['team']['id']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}\+00:00$/', $body['endedAt']);

        self::assertSame(
            [$done->getId(), $open->getId(), $added->getId()],
            array_map(static fn (array $item): int => $item['task']['id'], $body['items']),
        );
        foreach ($body['items'] as $item) {
            self::assertSame(['task', 'atClosing', 'archive', 'occurrence', 'closingComment'], array_keys($item));
            self::assertNull($item['archive']);
        }

        [$doneItem, $openItem, $addedItem] = $body['items'];
        self::assertSame('Done task', $doneItem['task']['title']);
        self::assertSame(
            ['id', 'addedAfterStart', 'addedAt', 'statusAtStart', 'statusAtEnd', 'plannedStoryPoints', 'initialTotalStoryPoints', 'expectedStatus', 'typeAtEntry', 'doneStoryPoints', 'revisedRemainingStoryPoints', 'revisedTotalStoryPoints'],
            array_keys($doneItem['occurrence']),
        );
        self::assertIsInt($doneItem['occurrence']['id']);
        self::assertFalse($doneItem['occurrence']['addedAfterStart']);
        self::assertSame('done', $doneItem['occurrence']['statusAtStart']);
        self::assertSame('done', $doneItem['occurrence']['statusAtEnd']);
        self::assertEquals(3.0, $doneItem['occurrence']['doneStoryPoints']);
        self::assertEquals(0.0, $doneItem['occurrence']['revisedRemainingStoryPoints']);
        self::assertEquals(3.0, $doneItem['occurrence']['revisedTotalStoryPoints']);
        self::assertSame(['id' => $type->getId(), 'name' => $type->getName()], $doneItem['occurrence']['typeAtEntry']);
        self::assertNull($doneItem['closingComment']);

        // Current state of the task in "task", participation data in "occurrence".
        self::assertSame('todo', $openItem['task']['status']);
        self::assertEquals(13.0, $openItem['task']['storyPoints']);
        self::assertSame('in_progress', $openItem['occurrence']['statusAtStart']);
        self::assertSame('in_progress', $openItem['occurrence']['statusAtEnd']);
        self::assertEquals(4.0, $openItem['occurrence']['plannedStoryPoints']);
        self::assertEquals(5.0, $openItem['occurrence']['initialTotalStoryPoints']);
        self::assertEquals(2.0, $openItem['occurrence']['doneStoryPoints']);
        self::assertEquals(4.0, $openItem['occurrence']['revisedRemainingStoryPoints']);
        self::assertEquals(6.0, $openItem['occurrence']['revisedTotalStoryPoints']);
        self::assertIsString($openItem['occurrence']['expectedStatus']);
        self::assertNotNull($openItem['closingComment']);
        self::assertSame(self::document('Harder than expected'), $openItem['closingComment']['content']);
        self::assertSame($this->alice->getId(), $openItem['closingComment']['author']['id']);
        self::assertSame($openItem['occurrence']['id'], $openItem['closingComment']['sprintOccurrence']['id']);

        self::assertTrue($addedItem['occurrence']['addedAfterStart']);
        // TASK 122: status of the task when it was added (To do).
        self::assertSame('todo', $addedItem['occurrence']['statusAtStart']);
        self::assertNull($addedItem['occurrence']['plannedStoryPoints']);
        self::assertSame('not_planned', $addedItem['occurrence']['expectedStatus']);
        self::assertSame('todo', $addedItem['occurrence']['statusAtEnd']);
        self::assertEquals(0.0, $addedItem['occurrence']['doneStoryPoints']);
        self::assertNull($addedItem['closingComment']);
    }

    /**
     * TASK 193: title, project and assignees frozen at the closing, next to the current task.
     */
    public function testExposesTheTitleProjectAndAssigneesFrozenAtTheClosing(): void
    {
        $this->loginAs('alice@example.com');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, 1, '-10 days');
        $task = $this->persistTask($team, $type, 'Title at closing', 0, 3.0, TaskStatus::InProgress);
        $em = $this->entityManager();
        $managed = $em->find(Task::class, $task->getId());
        self::assertNotNull($managed);
        $frozenProject = $managed->getProject();
        $managed->assign($em->find(Developer::class, $bob->getId()) ?? throw new \LogicException());
        $managed->assign($em->find(Developer::class, $this->alice->getId()) ?? throw new \LogicException());
        $em->flush();
        $this->persistPlanned($sprint, $task, 3.0);
        $this->close($team, [(int) $task->getId() => ['done' => 1.0, 'remaining' => 2.0, 'comment' => 'Partly done']]);

        // After the closing: renamed, moved to another project, reassigned.
        $em = $this->entityManager();
        $managed = $em->find(Task::class, $task->getId());
        self::assertNotNull($managed);
        $otherProject = new Project('Other project '.$this->suffix);
        $em->persist($otherProject);
        $managed->setTitle('Renamed after closing');
        $managed->moveToProject($otherProject);
        $managed->unassign($em->find(Developer::class, $bob->getId()) ?? throw new \LogicException());
        $managed->unassign($em->find(Developer::class, $this->alice->getId()) ?? throw new \LogicException());
        $managed->assign($em->find(Developer::class, $carol->getId()) ?? throw new \LogicException());
        $em->flush();
        $em->clear();

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId());

        self::assertResponseIsSuccessful();
        $items = $this->responseJson()['items'];
        self::assertCount(1, $items);
        $item = $items[0];

        // Frozen values.
        self::assertSame(['title', 'project', 'assignees'], array_keys($item['atClosing']));
        self::assertSame('Title at closing', $item['atClosing']['title']);
        self::assertSame(['id' => $frozenProject->getId(), 'name' => $frozenProject->getName()], $item['atClosing']['project']);
        self::assertSame(
            [
                ['id' => $bob->getId(), 'name' => 'Bob', 'avatar' => null],
                ['id' => $this->alice->getId(), 'name' => 'Alice', 'avatar' => null],
            ],
            $item['atClosing']['assignees'],
        );

        // Current view of the task, kept for the link to its detail.
        self::assertSame($task->getId(), $item['task']['id']);
        self::assertSame('Renamed after closing', $item['task']['title']);
        self::assertSame($otherProject->getId(), $item['task']['project']['id']);
        self::assertSame([$carol->getId()], array_column($item['task']['assignees'], 'id'));

        // The assignee filter applies to the frozen assignees, which are now shown.
        $this->client->request('GET', '/api/sprints/'.$sprint->getId().'?assignee='.$bob->getId());
        self::assertResponseIsSuccessful();
        $filtered = $this->responseJson()['items'];
        self::assertCount(1, $filtered);
        self::assertContains($bob->getId(), array_column($filtered[0]['atClosing']['assignees'], 'id'));
    }

    public function testArchivedTasksStayVisibleInTheSprint(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, 1, '-10 days');
        $task = $this->persistTask($team, $type, 'Abandoned', 0, 3.0, TaskStatus::InProgress);
        $this->persistPlanned($sprint, $task, 3.0);
        $this->close($team, [(int) $task->getId() => ['done' => 1.0, 'remaining' => 2.0, 'comment' => 'Partly done']]);

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$task->getId(), ['comment' => 'Not needed anymore', 'confirmed' => true]);
        self::assertResponseIsSuccessful();

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId());

        self::assertResponseIsSuccessful();
        $items = $this->responseJson()['items'];
        self::assertCount(1, $items);
        self::assertSame($task->getId(), $items[0]['task']['id']);
        self::assertSame('Abandoned', $items[0]['task']['title']);
        self::assertSame(['archivedAt', 'archivedBy', 'comment'], array_keys($items[0]['archive']));
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}\+00:00$/', $items[0]['archive']['archivedAt']);
        self::assertSame($this->alice->getId(), $items[0]['archive']['archivedBy']['id']);
        self::assertSame('Not needed anymore', $items[0]['archive']['comment']);
        self::assertEquals(1.0, $items[0]['occurrence']['doneStoryPoints']);
    }

    public function testActiveSprintIsRefused(): void
    {
        $this->loginAs('alice@example.com');
        [$team] = $this->newTeam();
        $sprint = $this->persistSprint($team, 1, '-1 day');

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId());

        self::assertResponseStatusCodeSame(409);
        self::assertIsString($this->responseJson()['error']);
    }

    public function testUnknownSprint(): void
    {
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('GET', '/api/sprints/999999999');

        self::assertResponseStatusCodeSame(404);
        self::assertIsString($this->responseJson()['error']);
    }

    public function testNoActionReopensTheSprint(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->closedSprint($team, $type, 1, '-3 days');
        $endedAt = $this->connection()->fetchOne('SELECT ended_at FROM sprint WHERE id = ?', [$sprint->getId()]);
        self::assertNotNull($endedAt);

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $this->client->jsonRequest($method, '/api/sprints/'.$sprint->getId(), ['endedAt' => null, 'active' => true]);
            self::assertResponseStatusCodeSame(405, $method);
        }
        foreach (['/reopen', '/restart', '/open'] as $path) {
            $this->client->jsonRequest('POST', '/api/sprints/'.$sprint->getId().$path);
            self::assertContains($this->client->getResponse()->getStatusCode(), [404, 405], $path);
        }

        self::assertSame($endedAt, $this->connection()->fetchOne('SELECT ended_at FROM sprint WHERE id = ?', [$sprint->getId()]));
        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId());
        self::assertResponseIsSuccessful();
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }

    /**
     * A sprint of the team with one task, closed through App\Service\Sprint\SprintClosing.
     */
    private function closedSprint(Team $team, TaskType $type, int $number, string $startedAt): Sprint
    {
        $sprint = $this->persistSprint($team, $number, $startedAt);
        $task = $this->persistTask($team, $type, 'Task of sprint '.$number, $number, 2.0, TaskStatus::Done);
        $this->persistPlanned($sprint, $task, 2.0);
        $this->close($team, [(int) $task->getId() => ['done' => 2.0, 'remaining' => null]]);

        return $sprint;
    }

    /**
     * @param array<int, array{done: ?float, remaining: ?float, comment?: ?string}> $entries
     */
    private function close(Team $team, array $entries): void
    {
        $em = $this->entityManager();
        $author = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($author);
        /** @var SprintClosing $closing */
        $closing = static::getContainer()->get('test.'.SprintClosing::class);
        $closing->close((int) $team->getId(), $entries, $author);
        $em->clear();
    }

    /**
     * @return array{Team, TaskType}
     */
    private function newTeam(): array
    {
        $em = $this->entityManager();
        $team = new Team('Closed sprint team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Closed sprint type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired(false);
        $em->persist($team);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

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
        $project = new Project('Closed sprint project '.$this->suffix.' '.bin2hex(random_bytes(3)));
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

    private function connection(): \Doctrine\DBAL\Connection
    {
        return $this->entityManager()->getConnection();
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
