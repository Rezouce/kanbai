<?php

namespace App\Tests\Functional\Backlog;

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
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use App\Tests\Functional\TaskViewComparisonTrait;

/**
 * TASK 035: GET /api/teams/{id}/backlog, any authenticated developer (App\Service\Task\Backlog
 * behind it).
 *
 * - 200 {"team": {"id", "name", "archived"}, "items": [...]}. Each item is the task JSON of
 *   GET /api/tasks/{id} (18 keys, App\Service\Task\TaskViewFactory) plus "inActiveSprint": bool.
 * - Only the tasks of that team, ordered by backlogPosition ASC then id ASC (first = top of
 *   the backlog).
 * - Archived tasks are never listed. Done tasks only with ?includeDone=1. Tasks in an active
 *   sprint only with ?includeInActiveSprint=1 (then inActiveSprint is true). Tasks whose sprints
 *   are all closed stay in the backlog (inActiveSprint false).
 * - readyForWork of each item is the one of GET /api/tasks/{id} (App\Service\Task\ReadyForWork).
 * - Anonymous: 401 JSON of the firewall. Unknown team: 404 {"error"}.
 */
final class BacklogApiTest extends WebTestCase
{
    use TaskViewComparisonTrait;

    private const string PASSWORD = 'S3cret-password!';

    /** @var list<string> */
    private const array TASK_KEYS = [
        'id', 'title', 'description', 'dod', 'project', 'team', 'type', 'storyPoints', 'status',
        'backlogPosition', 'blocked', 'readyForWork', 'approvalCount', 'requiredApprovals',
        'creator', 'assignees', 'version', 'createdAt', 'updatedAt',
    ];

    private KernelBrowser $client;
    private string $suffix;
    private int $sprintCount = 0;
    private Developer $alice;
    private Developer $bob;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->register('alice@example.com', 'Alice');
        $this->bob = $this->register('bob@example.com', 'Bob');
    }

    // ---------------------------------------------------------------- access

    public function testAnonymousBacklogIsRejected(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $this->persistTask($team, $type, 0);
        $teamId = $team->getId();

        $this->client->request('GET', '/api/teams/'.$teamId.'/backlog');

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
    }

    public function testTheBacklogOfAnUnknownTeamReturns404(): void
    {
        $this->loginAs('bob@example.com');

        $this->client->request('GET', '/api/teams/999999999/backlog');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- content

    public function testTheBacklogListsTheTasksOfTheTeamOrderedByPosition(): void
    {
        [$team, $type] = $this->newTeamWithType();
        [$otherTeam, $otherType] = $this->newTeamWithType();
        $bottom = $this->persistTask($team, $type, 5);
        $top = $this->persistTask($team, $type, -3);
        $middle = $this->persistTask($team, $type, 0);
        $this->persistTask($otherTeam, $otherType, -100);
        $this->loginAs('bob@example.com');

        $body = $this->backlog($team);

        self::assertSame(['id' => $team->getId(), 'name' => $team->getName(), 'archived' => false], $body['team']);
        self::assertSame([$top->getId(), $middle->getId(), $bottom->getId()], $this->ids($body));
    }

    public function testAnItemIsTheTaskJsonPlusInActiveSprint(): void
    {
        [$team, $type] = $this->newTeamWithType(1);
        $task = $this->persistTask($team, $type, 0);
        $this->loginAs('bob@example.com');

        $item = $this->backlog($team)['items'][0];

        $keys = array_keys($item);
        sort($keys);
        $expectedKeys = [...self::TASK_KEYS, 'inActiveSprint'];
        sort($expectedKeys);
        self::assertSame($expectedKeys, $keys);
        self::assertFalse($item['inActiveSprint']);

        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);
        $detail = $this->responseJson();
        unset($item['inActiveSprint']);
        self::assertTaskViewSameAsDetail($item, $detail);
    }

    public function testReadyForWorkOfEachItemIsTheOneOfTheTask(): void
    {
        [$team, $noApproval] = $this->newTeamWithType(0);
        $oneApproval = $this->newAssociatedType($team, 1);
        $ready = $this->persistTask($team, $noApproval, 0);
        $notApproved = $this->persistTask($team, $oneApproval, 1);
        $approved = $this->persistTask($team, $oneApproval, 2);
        $blocked = $this->persistTask($team, $noApproval, 3);
        $approved->approve($this->managed($this->bob));
        $blocked->block($this->managed($this->bob), 'Waiting for the API');
        $this->entityManager()->flush();
        $this->loginAs('bob@example.com');

        $body = $this->backlog($team);

        self::assertSame(
            [$ready->getId(), $notApproved->getId(), $approved->getId(), $blocked->getId()],
            $this->ids($body),
        );
        self::assertSame([true, false, true, false], array_column($body['items'], 'readyForWork'));
    }

    /**
     * TASK 174: the backlog is built with a bounded number of queries (no N+1 per task), with
     * tasks of distinct projects, each assigned and approved.
     */
    public function testTheNumberOfQueriesDoesNotDependOnTheNumberOfTasks(): void
    {
        $this->loginAs('bob@example.com');

        $fewQueries = $this->countBacklogQueries(2);
        $manyQueries = $this->countBacklogQueries(8);

        self::assertSame($fewQueries, $manyQueries, 'the number of queries of the backlog does not grow with the number of tasks');
    }

    public function testArchivedTasksAreNeverListed(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $kept = $this->persistTask($team, $type, 1);
        $archived = $this->persistTask($team, $type, 0);
        $this->addToSprint($archived, closed: true);
        $archived = $this->managed($archived);
        $archived->archive($this->managed($this->bob), 'Abandoned');
        $this->entityManager()->flush();
        $this->loginAs('bob@example.com');

        foreach (['', '?includeDone=1', '?includeInActiveSprint=1', '?includeDone=1&includeInActiveSprint=1'] as $query) {
            self::assertSame([$kept->getId()], $this->ids($this->backlog($team, $query)), 'query: '.$query);
        }
    }

    public function testDoneTasksAreHiddenUnlessIncludeDoneIsRequested(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $todo = $this->persistTask($team, $type, 2);
        $done = $this->persistTask($team, $type, 0);
        $inProgress = $this->persistTask($team, $type, 1);
        $this->setTaskStatus($done, TaskStatus::Done);
        $this->setTaskStatus($inProgress, TaskStatus::InProgress);
        $this->loginAs('bob@example.com');

        self::assertSame([$inProgress->getId(), $todo->getId()], $this->ids($this->backlog($team)));
        $withDone = $this->backlog($team, '?includeDone=1');
        self::assertSame([$done->getId(), $inProgress->getId(), $todo->getId()], $this->ids($withDone));
        self::assertSame('done', $withDone['items'][0]['status']);
    }

    public function testTasksInAnActiveSprintAreHiddenUnlessIncludeInActiveSprintIsRequested(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $backlogOnly = $this->persistTask($team, $type, 1);
        $inSprint = $this->persistTask($team, $type, 0);
        $this->addToSprint($inSprint, closed: false);
        $this->loginAs('bob@example.com');

        self::assertSame([$backlogOnly->getId()], $this->ids($this->backlog($team)));

        $shown = $this->backlog($team, '?includeInActiveSprint=1');
        self::assertSame([$inSprint->getId(), $backlogOnly->getId()], $this->ids($shown));
        self::assertSame([true, false], array_column($shown['items'], 'inActiveSprint'));
    }

    public function testTasksOfAClosedSprintStayInTheBacklog(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $task = $this->persistTask($team, $type, 0);
        $this->addToSprint($task, closed: true);
        $this->loginAs('bob@example.com');

        $items = $this->backlog($team)['items'];

        self::assertSame([$task->getId()], $this->ids($this->backlog($team)));
        self::assertFalse($items[0]['inActiveSprint']);
    }

    public function testFiltersNeverChangeTheOrderOfTheTasks(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $first = $this->persistTask($team, $type, -2);
        $done = $this->persistTask($team, $type, -1);
        $inSprint = $this->persistTask($team, $type, 0);
        $last = $this->persistTask($team, $type, 1);
        $this->setTaskStatus($done, TaskStatus::Done);
        $this->addToSprint($inSprint, closed: false);
        $this->loginAs('bob@example.com');

        self::assertSame(
            [$first->getId(), $done->getId(), $inSprint->getId(), $last->getId()],
            $this->ids($this->backlog($team, '?includeDone=1&includeInActiveSprint=1')),
        );
        self::assertSame([$first->getId(), $last->getId()], $this->ids($this->backlog($team)));
    }

    public function testTheBacklogOfAnArchivedTeamIsStillListed(): void
    {
        [$team, $type] = $this->newTeamWithType();
        $task = $this->persistTask($team, $type, 0);
        $team = $this->managed($team);
        $team->archive();
        $this->entityManager()->flush();
        $this->loginAs('bob@example.com');

        $body = $this->backlog($team);

        self::assertTrue($body['team']['archived']);
        self::assertSame([$task->getId()], $this->ids($body));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Queries of GET /api/teams/{id}/backlog (Doctrine collector of the profiler) for a new team
     * holding $taskCount tasks, each of its own project, assigned to Bob and approved by Bob.
     */
    private function countBacklogQueries(int $taskCount): int
    {
        [$team, $type] = $this->newTeamWithType(1);
        for ($i = 0; $i < $taskCount; ++$i) {
            $task = $this->persistTask($team, $type, $i);
            $task->assign($this->managed($this->bob));
            $task->approve($this->managed($this->bob));
        }
        $this->entityManager()->flush();
        $this->entityManager()->clear();

        $this->client->enableProfiler();
        $body = $this->backlog($team);
        self::assertCount($taskCount, $body['items']);
        self::assertSame(array_fill(0, $taskCount, 1), array_column($body['items'], 'approvalCount'));
        self::assertSame(array_fill(0, $taskCount, true), array_column($body['items'], 'readyForWork'));

        $profile = $this->client->getProfile();
        self::assertNotFalse($profile);
        /** @var \Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector $collector */
        $collector = $profile->getCollector('db');

        return $collector->getQueryCount();
    }

    /**
     * @return array<string, mixed>
     */
    private function backlog(Team $team, string $query = ''): array
    {
        $this->client->request('GET', '/api/teams/'.$team->getId().'/backlog'.$query);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<int>
     */
    private function ids(array $body): array
    {
        return array_map(static fn (array $item): int => $item['id'], $body['items']);
    }

    /**
     * @return array{Team, TaskType}
     */
    private function newTeamWithType(int $requiredApprovals = 0): array
    {
        $team = new Team('Backlog team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $this->entityManager()->persist($team);
        $this->entityManager()->flush();

        return [$team, $this->newAssociatedType($team, $requiredApprovals)];
    }

    private function newAssociatedType(Team $team, int $requiredApprovals): TaskType
    {
        $em = $this->entityManager();
        $type = new TaskType('Backlog type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($this->managed($team), $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return $type;
    }

    private function persistTask(Team $team, TaskType $type, int $position): Task
    {
        $em = $this->entityManager();
        $project = new Project('Backlog project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task('Backlog task', $project, $this->managed($team), $this->managed($type), $this->managed($this->alice));
        $task->setBacklogPosition($position);
        $em->persist($project);
        $em->persist($task);
        $em->flush();

        return $task;
    }

    /**
     * A sprint of the task's team, active, or closed when $closed (the task is then recorded as
     * closed in it). Each call creates a new sprint: one active sprint per team at most.
     */
    private function addToSprint(Task $task, bool $closed): void
    {
        $em = $this->entityManager();
        $task = $this->managed($task);
        $sprint = new Sprint($task->getTeam(), ++$this->sprintCount, 'Sprint '.$this->sprintCount.' - '.$this->suffix, new \DateTimeImmutable('-2 weeks'));
        $occurrence = SprintOccurrence::planned($sprint, $task, null);
        if ($closed) {
            $occurrence->recordClosing($task->getStatus(), 0.0, null);
            $sprint->close(new \DateTimeImmutable('-1 day'));
        }
        $em->persist($sprint);
        $em->persist($occurrence);
        $em->flush();
    }

    /**
     * No transition API yet: the status is set in the database.
     */
    private function setTaskStatus(Task $task, TaskStatus $status): void
    {
        $this->connection()->executeStatement('UPDATE task SET status = ? WHERE id = ?', [$status->value, $task->getId()]);
        $this->entityManager()->refresh($task);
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

    /**
     * Entity of the current kernel's entity manager (the kernel is rebooted between requests).
     *
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function managed(object $entity): object
    {
        $em = $this->entityManager();
        if ($em->contains($entity)) {
            return $entity;
        }
        $managed = $em->find($entity::class, $entity->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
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
