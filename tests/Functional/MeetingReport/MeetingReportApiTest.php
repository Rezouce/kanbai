<?php

namespace App\Tests\Functional\MeetingReport;

use App\Domain\Task\TaskStatus;
use App\Entity\Blockage;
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
 * TASK 058: HTML meeting view of a closed sprint. The page is fed by the JSON below (authenticated,
 * read only; logic in App\Service\Sprint\MeetingReport, the sprint itself comes from
 * App\Service\Sprint\ClosedSprintConsultation).
 *
 * GET /api/sprints/{id}/meeting-report?project=&type=&assignee=&team=&status=
 * - 200 {"sprint": {"id", "number", "name", "team", "startedAt", "endedAt"}, "rows": [...]}, rows in
 *   the order the tasks entered the sprint, one per participation, each:
 *   {"id": occurrence id,
 *    "project": {"id", "name"}, "title", "type": {"id", "name"} (type at entry),
 *    "assignees": [developer summary] (current assignees of the task),
 *    "addedAfterStart": bool,
 *    "statusAtStart": "todo" | "in_progress" | "done" | "not_planned" (TASK 104: "not_planned" for a
 *    task added during the sprint, never null), "statusAtEnd": string,
 *    "expectedStatus": "in_progress" | "done" | "not_planned" (computed when the task entered the
 *    sprint: in_progress when planned < estimated total or when neither is known, done otherwise, not_planned when added
 *    during the sprint; never "blocked", a blockage does not change it),
 *    "storyPoints": {"planned", "initialTotal", "done", "revisedRemaining", "revisedTotal"},
 *    "comments": [{"kind": "blockage" | "closing" | "archive", "text": plain text,
 *                  "author": developer summary or null, "at": date}]}
 *   Comments: the blockages overlapping the participation (blockedAt ASC, then id), then the closing
 *   comment, then the archive comment (deletion of the task, TASK 034) when the task is archived.
 *   The DoD is never included.
 * - Filters: same semantics as GET /api/sprints/{id} (TASK 055/057): each filter ORs its values, the
 *   filters are ANDed, filters only restrict the rows, the order is unchanged. Invalid value: 422.
 * - 404 {"error"}: unknown sprint. 409 {"error"}: the sprint is still active.
 * Anonymous: 401.
 */
final class MeetingReportApiTest extends WebTestCase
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
        $this->client->jsonRequest('GET', '/api/sprints/1/meeting-report');

        self::assertResponseStatusCodeSame(401);
    }

    public function testReportShowsTheSprintRowsAndRelevantComments(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, 1, '-10 days');

        $done = $this->persistTask($team, $type, 'Done task', 0, 3.0, TaskStatus::Done);
        $this->persistPlanned($sprint, $done, 3.0);

        $open = $this->persistTask($team, $type, 'Open task', 1, 5.0, TaskStatus::InProgress);
        $this->persistPlanned($sprint, $open, 4.0);
        // Blocked during the sprint: its comment is relevant, the blockage does not change the expected status.
        $this->persistBlockage($open, 'Waiting for the API', '-5 days', null);
        // Blocked and unblocked before the sprint started: not relevant.
        $this->persistBlockage($open, 'Old blockage', '-30 days', '-20 days');

        $added = $this->persistTask($team, $type, 'Added task', 2, 2.0, TaskStatus::ToDo);
        $this->persistAdded($sprint, $added);

        $this->close($team, [
            (int) $done->getId() => ['done' => 3.0, 'remaining' => null],
            (int) $open->getId() => ['done' => 2.0, 'remaining' => 4.0, 'comment' => 'Harder than expected'],
            (int) $added->getId() => ['done' => 0.0, 'remaining' => 2.0],
        ]);

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId().'/meeting-report');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $body = $this->responseJson();
        self::assertSame(['sprint', 'rows'], array_keys($body));
        self::assertSame($sprint->getId(), $body['sprint']['id']);
        self::assertSame($team->getId(), $body['sprint']['team']['id']);
        self::assertSame(['Done task', 'Open task', 'Added task'], array_column($body['rows'], 'title'));

        [$doneRow, $openRow, $addedRow] = $body['rows'];

        self::assertSame(
            ['id', 'project', 'title', 'type', 'assignees', 'addedAfterStart', 'statusAtStart', 'statusAtEnd', 'expectedStatus', 'storyPoints', 'comments'],
            array_keys($doneRow),
        );
        self::assertSame('Done task', $doneRow['title']);
        self::assertSame(['id' => $type->getId(), 'name' => $type->getName()], $doneRow['type']);
        self::assertSame($done->getProject()->getId(), $doneRow['project']['id']);
        self::assertIsArray($doneRow['assignees']);
        self::assertFalse($doneRow['addedAfterStart']);
        self::assertSame('done', $doneRow['statusAtStart']);
        self::assertSame('done', $doneRow['statusAtEnd']);
        self::assertSame('done', $doneRow['expectedStatus']);
        self::assertSame([], $doneRow['comments']);
        self::assertEquals(3.0, $doneRow['storyPoints']['planned']);
        self::assertEquals(3.0, $doneRow['storyPoints']['initialTotal']);
        self::assertEquals(3.0, $doneRow['storyPoints']['done']);
        self::assertEquals(0.0, $doneRow['storyPoints']['revisedRemaining']);
        self::assertEquals(3.0, $doneRow['storyPoints']['revisedTotal']);

        self::assertSame('Open task', $openRow['title']);
        self::assertSame('in_progress', $openRow['statusAtStart']);
        self::assertSame('in_progress', $openRow['statusAtEnd']);
        self::assertSame('in_progress', $openRow['expectedStatus']);
        self::assertSame(['blockage', 'closing'], array_column($openRow['comments'], 'kind'));
        self::assertSame('Waiting for the API', $openRow['comments'][0]['text']);
        self::assertSame('Alice', $openRow['comments'][0]['author']['name']);
        self::assertSame('Harder than expected', $openRow['comments'][1]['text']);
        self::assertEquals(4.0, $openRow['storyPoints']['planned']);
        self::assertEquals(5.0, $openRow['storyPoints']['initialTotal']);
        self::assertEquals(2.0, $openRow['storyPoints']['done']);
        self::assertEquals(4.0, $openRow['storyPoints']['revisedRemaining']);
        self::assertEquals(6.0, $openRow['storyPoints']['revisedTotal']);

        self::assertSame('Added task', $addedRow['title']);
        self::assertTrue($addedRow['addedAfterStart']);
        // TASK 104: the API names the initial status of an added task explicitly.
        self::assertSame('not_planned', $addedRow['statusAtStart']);
        self::assertSame('todo', $addedRow['statusAtEnd']);
        self::assertSame('not_planned', $addedRow['expectedStatus']);
        self::assertNull($addedRow['storyPoints']['planned']);
        self::assertSame([], $addedRow['comments']);
    }

    public function testFiltersRestrictTheRows(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, 1, '-10 days');
        $done = $this->persistTask($team, $type, 'Done task', 0, 3.0, TaskStatus::Done);
        $this->persistPlanned($sprint, $done, 3.0);
        $open = $this->persistTask($team, $type, 'Open task', 1, 5.0, TaskStatus::InProgress);
        $this->persistPlanned($sprint, $open, 4.0);
        $this->close($team, [
            (int) $done->getId() => ['done' => 3.0, 'remaining' => null],
            (int) $open->getId() => ['done' => 2.0, 'remaining' => 4.0, 'comment' => 'Harder than expected'],
        ]);
        $base = '/api/sprints/'.$sprint->getId().'/meeting-report';

        $this->client->jsonRequest('GET', $base.'?status=done');
        self::assertResponseIsSuccessful();
        self::assertSame(['Done task'], array_column($this->responseJson()['rows'], 'title'));

        $this->client->jsonRequest('GET', $base.'?project='.$open->getProject()->getId());
        self::assertResponseIsSuccessful();
        self::assertSame(['Open task'], array_column($this->responseJson()['rows'], 'title'));

        $this->client->jsonRequest('GET', $base.'?status=done&project='.$open->getProject()->getId());
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->responseJson()['rows']);

        $this->client->jsonRequest('GET', $base.'?status=blocked');
        self::assertResponseStatusCodeSame(422);
        self::assertIsString($this->responseJson()['error']);
    }

    public function testArchivedTaskKeepsItsDeletionComment(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, 1, '-10 days');
        $task = $this->persistTask($team, $type, 'Abandoned', 0, 3.0, TaskStatus::InProgress);
        $this->persistPlanned($sprint, $task, 2.0);
        $this->close($team, [(int) $task->getId() => ['done' => 2.0, 'remaining' => 1.0]]);

        $this->client->jsonRequest('DELETE', '/api/tasks/'.$task->getId(), ['comment' => 'Not needed anymore', 'confirmed' => true]);
        self::assertResponseIsSuccessful();

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId().'/meeting-report');

        self::assertResponseIsSuccessful();
        $rows = $this->responseJson()['rows'];
        self::assertCount(1, $rows);
        self::assertSame('in_progress', $rows[0]['expectedStatus']);
        self::assertSame(['archive'], array_column($rows[0]['comments'], 'kind'));
        self::assertSame('Not needed anymore', $rows[0]['comments'][0]['text']);
    }

    /**
     * TASK 104: a task blocked when the sprint starts keeps an expected status computed from its
     * story points (in_progress when planned < estimated, done otherwise), never "blocked"; the
     * initial status of an added task is "not_planned"; the closing comment explaining a change of
     * story points and the blockage comments are visible; initial and revised totals are distinct.
     */
    public function testExpectedStatusIsNeverBlockedAndAddedTasksAreNotPlanned(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, 1, '-10 days');

        $partial = $this->persistTask($team, $type, 'Blocked partial', 0, 5.0, TaskStatus::InProgress);
        $this->persistBlockage($partial, 'Blocked before the start', '-15 days', null);
        $this->persistPlanned($sprint, $partial, 2.0);

        $whole = $this->persistTask($team, $type, 'Blocked whole', 1, 3.0, TaskStatus::ToDo);
        $this->persistBlockage($whole, 'Waiting for the design', '-12 days', '-2 days');
        $this->persistPlanned($sprint, $whole, 3.0);

        $added = $this->persistTask($team, $type, 'Added later', 2, 2.0, TaskStatus::ToDo);
        $this->persistAdded($sprint, $added);

        $this->close($team, [
            (int) $partial->getId() => ['done' => 1.0, 'remaining' => 6.0, 'comment' => 'Scope grew: 7 points now'],
            (int) $whole->getId() => ['done' => 0.0, 'remaining' => 3.0, 'comment' => 'Still blocked'],
            (int) $added->getId() => ['done' => 0.0, 'remaining' => 2.0],
        ]);

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId().'/meeting-report');

        self::assertResponseIsSuccessful();
        $rows = $this->responseJson()['rows'];
        self::assertSame(['Blocked partial', 'Blocked whole', 'Added later'], array_column($rows, 'title'));
        [$partialRow, $wholeRow, $addedRow] = $rows;

        foreach ($rows as $row) {
            self::assertContains($row['expectedStatus'], ['in_progress', 'done', 'not_planned']);
            self::assertContains($row['statusAtStart'], ['todo', 'in_progress', 'done', 'not_planned']);
            self::assertArrayNotHasKey('dod', $row);
        }

        self::assertSame('in_progress', $partialRow['expectedStatus']);
        self::assertSame('in_progress', $partialRow['statusAtStart']);
        self::assertSame(['blockage', 'closing'], array_column($partialRow['comments'], 'kind'));
        self::assertSame('Blocked before the start', $partialRow['comments'][0]['text']);
        self::assertSame('Scope grew: 7 points now', $partialRow['comments'][1]['text']);
        self::assertEquals(2.0, $partialRow['storyPoints']['planned']);
        self::assertEquals(5.0, $partialRow['storyPoints']['initialTotal']);
        self::assertEquals(1.0, $partialRow['storyPoints']['done']);
        self::assertEquals(6.0, $partialRow['storyPoints']['revisedRemaining']);
        self::assertEquals(7.0, $partialRow['storyPoints']['revisedTotal']);

        self::assertSame('done', $wholeRow['expectedStatus']);
        self::assertSame('todo', $wholeRow['statusAtStart']);
        self::assertSame(['blockage', 'closing'], array_column($wholeRow['comments'], 'kind'));
        self::assertSame('Still blocked', $wholeRow['comments'][1]['text']);

        self::assertTrue($addedRow['addedAfterStart']);
        self::assertSame('not_planned', $addedRow['statusAtStart']);
        self::assertSame('not_planned', $addedRow['expectedStatus']);
        self::assertSame('todo', $addedRow['statusAtEnd']);
        self::assertNull($addedRow['storyPoints']['planned']);
    }

    public function testActiveSprintIsRefused(): void
    {
        $this->loginAs('alice@example.com');
        [$team] = $this->newTeam();
        $sprint = $this->persistSprint($team, 1, '-1 day');

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId().'/meeting-report');

        self::assertResponseStatusCodeSame(409);
        self::assertIsString($this->responseJson()['error']);
    }

    public function testUnknownSprint(): void
    {
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('GET', '/api/sprints/999999999/meeting-report');

        self::assertResponseStatusCodeSame(404);
        self::assertIsString($this->responseJson()['error']);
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
        $team = new Team('Meeting team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Meeting type '.$this->suffix.' '.bin2hex(random_bytes(3)));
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

    /**
     * @param string      $blockedAt   relative date of the blockage
     * @param string|null $unblockedAt relative date of the unblocking, null while still blocked
     */
    private function persistBlockage(Task $task, string $comment, string $blockedAt, ?string $unblockedAt): void
    {
        $em = $this->entityManager();
        $task = $em->find(Task::class, $task->getId());
        $alice = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($task);
        self::assertNotNull($alice);
        $blockage = new Blockage($task, $alice, $comment, new \DateTimeImmutable($blockedAt));
        if (null !== $unblockedAt) {
            $blockage->close($alice, new \DateTimeImmutable($unblockedAt));
        }
        $em->persist($blockage);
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
        $project = new Project('Meeting project '.$this->suffix.' '.bin2hex(random_bytes(3)));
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
