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
 * TASK 156: GET /api/sprints/{id}/meeting-report for the active sprint, and values frozen at the
 * closing of a sprint (same response shape as MeetingReportApiTest).
 *
 * Active sprint (decision recorded in Kanbai.md §15):
 * - 200, "sprint.endedAt" null; project, title and assignees are the current ones of the task;
 * - for every row "statusAtEnd", "storyPoints.done", "storyPoints.revisedRemaining" and
 *   "storyPoints.revisedTotal" are null (the task is not closed yet), the start snapshot (statusAtStart,
 *   expectedStatus, planned, initialTotal) is the one of the occurrence; no closing comment, the
 *   blockages overlapping the participation so far are listed;
 * - filters: project, assignees and status are the current ones of the task.
 *
 * Closed sprint: project, title and assignees (in their order) are the ones at the closing of the
 * sprint (stored on the occurrence by SprintOccurrence::recordClosing()): renaming the task, moving
 * it to another project or changing its assignees afterwards changes neither the rows nor the
 * project and assignee filters.
 */
final class MeetingReportActiveAndFrozenApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;
    private Developer $bob;
    private Developer $carol;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->register('alice-'.$this->suffix.'@example.com', 'Alice');
        $this->bob = $this->register('bob-'.$this->suffix.'@example.com', 'Bob');
        $this->carol = $this->register('carol-'.$this->suffix.'@example.com', 'Carol');
    }

    public function testActiveSprintReportShowsTheCurrentValues(): void
    {
        $this->loginAs('alice-'.$this->suffix.'@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, 1, '-5 days');

        $open = $this->persistTask($team, $type, 'Open task', 0, 5.0, TaskStatus::InProgress, [$this->bob]);
        $this->persistPlanned($sprint, $open, 4.0);
        $this->persistBlockage($open, 'Waiting for the API', '-2 days', null);

        $added = $this->persistTask($team, $type, 'Added task', 1, 2.0, TaskStatus::ToDo, []);
        $this->persistAdded($sprint, $added);

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId().'/meeting-report');

        self::assertResponseIsSuccessful();
        $body = $this->responseJson();
        self::assertSame(['sprint', 'rows'], array_keys($body));
        self::assertSame($sprint->getId(), $body['sprint']['id']);
        self::assertNull($body['sprint']['endedAt']);
        self::assertSame(['Open task', 'Added task'], array_column($body['rows'], 'title'));
        [$openRow, $addedRow] = $body['rows'];

        self::assertSame(
            ['id', 'project', 'title', 'type', 'assignees', 'addedAfterStart', 'statusAtStart', 'statusAtEnd', 'expectedStatus', 'storyPoints', 'comments'],
            array_keys($openRow),
        );
        self::assertSame($open->getProject()->getId(), $openRow['project']['id']);
        self::assertSame([$this->bob->getId()], array_column($openRow['assignees'], 'id'));
        self::assertFalse($openRow['addedAfterStart']);
        self::assertSame('in_progress', $openRow['statusAtStart']);
        self::assertNull($openRow['statusAtEnd']);
        self::assertSame('in_progress', $openRow['expectedStatus']);
        self::assertEquals(4.0, $openRow['storyPoints']['planned']);
        self::assertEquals(5.0, $openRow['storyPoints']['initialTotal']);
        self::assertNull($openRow['storyPoints']['done']);
        self::assertNull($openRow['storyPoints']['revisedRemaining']);
        self::assertNull($openRow['storyPoints']['revisedTotal']);
        self::assertSame(['blockage'], array_column($openRow['comments'], 'kind'));
        self::assertSame('Waiting for the API', $openRow['comments'][0]['text']);

        self::assertTrue($addedRow['addedAfterStart']);
        self::assertSame('not_planned', $addedRow['statusAtStart']);
        self::assertSame('not_planned', $addedRow['expectedStatus']);
        self::assertNull($addedRow['statusAtEnd']);
        self::assertSame([], $addedRow['assignees']);

        // Still active: a change of the task is reflected immediately.
        $this->modifyTask($open, 'Renamed open task', null, [$this->carol]);

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId().'/meeting-report');

        self::assertResponseIsSuccessful();
        $openRow = $this->responseJson()['rows'][0];
        self::assertSame('Renamed open task', $openRow['title']);
        self::assertSame([$this->carol->getId()], array_column($openRow['assignees'], 'id'));
    }

    public function testActiveSprintFiltersUseTheCurrentValues(): void
    {
        $this->loginAs('alice-'.$this->suffix.'@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, 1, '-5 days');
        $open = $this->persistTask($team, $type, 'Open task', 0, 5.0, TaskStatus::InProgress, [$this->bob]);
        $this->persistPlanned($sprint, $open, 4.0);
        $todo = $this->persistTask($team, $type, 'Todo task', 1, 3.0, TaskStatus::ToDo, [$this->carol]);
        $this->persistPlanned($sprint, $todo, 3.0);
        $base = '/api/sprints/'.$sprint->getId().'/meeting-report';

        $this->client->jsonRequest('GET', $base.'?status=in_progress');
        self::assertResponseIsSuccessful();
        self::assertSame(['Open task'], array_column($this->responseJson()['rows'], 'title'));

        $this->client->jsonRequest('GET', $base.'?assignee='.$this->carol->getId());
        self::assertResponseIsSuccessful();
        self::assertSame(['Todo task'], array_column($this->responseJson()['rows'], 'title'));

        $this->client->jsonRequest('GET', $base.'?project='.$open->getProject()->getId());
        self::assertResponseIsSuccessful();
        self::assertSame(['Open task'], array_column($this->responseJson()['rows'], 'title'));

        $this->client->jsonRequest('GET', $base.'?status=blocked');
        self::assertResponseStatusCodeSame(422);
    }

    public function testClosedSprintReportKeepsTheValuesOfTheClosing(): void
    {
        $this->loginAs('alice-'.$this->suffix.'@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, 1, '-10 days');
        $task = $this->persistTask($team, $type, 'Original title', 0, 5.0, TaskStatus::InProgress, [$this->bob, $this->alice]);
        $this->persistPlanned($sprint, $task, 4.0);
        $originalProject = $task->getProject();
        $this->close($team, [(int) $task->getId() => ['done' => 2.0, 'remaining' => 4.0, 'comment' => 'Harder than expected']]);

        $newProject = $this->persistProject();
        $this->modifyTask($task, 'Renamed title', $newProject, [$this->carol]);

        $base = '/api/sprints/'.$sprint->getId().'/meeting-report';
        $this->client->jsonRequest('GET', $base);

        self::assertResponseIsSuccessful();
        $rows = $this->responseJson()['rows'];
        self::assertCount(1, $rows);
        self::assertSame('Original title', $rows[0]['title']);
        self::assertSame(['id' => $originalProject->getId(), 'name' => $originalProject->getName()], $rows[0]['project']);
        self::assertSame([$this->bob->getId(), $this->alice->getId()], array_column($rows[0]['assignees'], 'id'));
        self::assertSame('in_progress', $rows[0]['statusAtEnd']);

        $this->client->jsonRequest('GET', $base.'?assignee='.$this->bob->getId());
        self::assertResponseIsSuccessful();
        self::assertSame(['Original title'], array_column($this->responseJson()['rows'], 'title'));

        $this->client->jsonRequest('GET', $base.'?assignee='.$this->carol->getId());
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->responseJson()['rows']);

        $this->client->jsonRequest('GET', $base.'?project='.$originalProject->getId());
        self::assertResponseIsSuccessful();
        self::assertSame(['Original title'], array_column($this->responseJson()['rows'], 'title'));

        $this->client->jsonRequest('GET', $base.'?project='.$newProject->getId());
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->responseJson()['rows']);
    }

    /**
     * @param list<Developer> $assignees the new assignees, replacing the current ones
     */
    private function modifyTask(Task $task, string $title, ?Project $project, array $assignees): void
    {
        $em = $this->entityManager();
        $task = $em->find(Task::class, $task->getId());
        self::assertNotNull($task);
        $task->setTitle($title);
        if (null !== $project) {
            $project = $em->find(Project::class, $project->getId());
            self::assertNotNull($project);
            $task->moveToProject($project);
        }
        foreach ($task->getAssignees() as $assignee) {
            $task->unassign($assignee);
        }
        foreach ($assignees as $assignee) {
            $developer = $em->find(Developer::class, $assignee->getId());
            self::assertNotNull($developer);
            $task->assign($developer);
        }
        $em->flush();
        $em->clear();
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

    private function persistProject(): Project
    {
        $em = $this->entityManager();
        $project = new Project('Meeting project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $em->persist($project);
        $em->flush();

        return $project;
    }

    /**
     * @param list<Developer> $assignees
     */
    private function persistTask(Team $team, TaskType $type, string $title, int $position, ?float $storyPoints, TaskStatus $status, array $assignees): Task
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
        foreach ($assignees as $assignee) {
            $developer = $em->find(Developer::class, $assignee->getId());
            self::assertNotNull($developer);
            $task->assign($developer);
        }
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
