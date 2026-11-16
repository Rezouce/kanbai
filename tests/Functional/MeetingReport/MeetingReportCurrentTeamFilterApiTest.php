<?php

namespace App\Tests\Functional\MeetingReport;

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
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 157 (replaces the TASK 124 rule, decision in Kanbai.md §15): on a closed sprint, the team
 * filter (?team=) reads the current team of the task, not the team of the sprint (which every task
 * of the sprint shares, so filtering on it was useless). A task that took part in the sprint S of
 * team A and was moved to team B afterwards (POST /api/tasks/{id}/team, TASK 032/117) is found in
 * S with ?team=B and is no longer listed with ?team=A.
 *
 * Applies to GET /api/sprints/{id}/meeting-report and GET /api/sprints/{id} (closed sprint
 * consultation, same filter). Without filter, the report is unchanged by the move. Historical data
 * is not modified: the occurrence keeps its sprint, the sprint keeps its team.
 */
final class MeetingReportCurrentTeamFilterApiTest extends WebTestCase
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
        $this->loginAs('alice@example.com');
    }

    public function testMeetingReportFiltersByTheCurrentTeamOfTheTaskAfterItMoved(): void
    {
        [$teamA, $teamB, $sprint, $moved, $stayed] = $this->closedSprintThenMove();
        $base = '/api/sprints/'.$sprint->getId().'/meeting-report';

        $this->client->jsonRequest('GET', $base.'?team='.$teamB->getId());
        self::assertResponseIsSuccessful();
        $body = $this->responseJson();
        self::assertSame($teamA->getId(), $body['sprint']['team']['id']);
        self::assertSame(['Moved task'], array_column($body['rows'], 'title'));
        self::assertSame($this->occurrenceId($sprint, $moved), $body['rows'][0]['id']);

        $this->client->jsonRequest('GET', $base.'?team='.$teamA->getId());
        self::assertResponseIsSuccessful();
        $body = $this->responseJson();
        self::assertSame($teamA->getId(), $body['sprint']['team']['id']);
        self::assertSame(['Stayed task'], array_column($body['rows'], 'title'));

        // The values of the filter are ORed.
        $this->client->jsonRequest('GET', $base.'?team='.$teamB->getId().'&team='.$teamA->getId());
        self::assertResponseIsSuccessful();
        self::assertSame(['Moved task', 'Stayed task'], array_column($this->responseJson()['rows'], 'title'));

        // Without filter, the report is unchanged by the move.
        $this->client->jsonRequest('GET', $base);
        self::assertResponseIsSuccessful();
        self::assertSame(['Moved task', 'Stayed task'], array_column($this->responseJson()['rows'], 'title'));

        $this->assertHistoryUntouched($sprint, $teamA, $moved, $stayed);
    }

    public function testClosedSprintConsultationFiltersByTheCurrentTeamOfTheTaskAfterItMoved(): void
    {
        [$teamA, $teamB, $sprint, $moved, $stayed] = $this->closedSprintThenMove();
        $base = '/api/sprints/'.$sprint->getId();

        $this->client->request('GET', $base.'?team='.$teamB->getId());
        self::assertResponseIsSuccessful();
        $body = $this->responseJson();
        self::assertSame([$moved->getId()], $this->itemTaskIds($body));
        self::assertSame($teamB->getId(), $body['items'][0]['task']['team']['id']);

        $this->client->request('GET', $base.'?team='.$teamA->getId());
        self::assertResponseIsSuccessful();
        self::assertSame([$stayed->getId()], $this->itemTaskIds($this->responseJson()));

        $this->client->request('GET', $base);
        self::assertResponseIsSuccessful();
        self::assertSame([$moved->getId(), $stayed->getId()], $this->itemTaskIds($this->responseJson()));

        $this->assertHistoryUntouched($sprint, $teamA, $moved, $stayed);
    }

    /**
     * Sprint S of team A with T (in progress, will move) and U (stays), S closed, then T moved to
     * team B through the API.
     *
     * @return array{Team, Team, Sprint, Task, Task}
     */
    private function closedSprintThenMove(): array
    {
        $teamA = $this->persistTeam('A');
        $teamB = $this->persistTeam('B');
        $type = $this->persistType();
        $this->persistAssociation($teamA, $type);
        $this->persistAssociation($teamB, $type);
        $sprint = $this->persistSprint($teamA);

        $moved = $this->persistTask($teamA, $type, 'Moved task', 0, 3.0, TaskStatus::InProgress);
        $this->persistPlanned($sprint, $moved, 3.0);
        $stayed = $this->persistTask($teamA, $type, 'Stayed task', 1, 2.0, TaskStatus::Done);
        $this->persistPlanned($sprint, $stayed, 2.0);

        $this->close($teamA, [
            (int) $moved->getId() => ['done' => 1.0, 'remaining' => 2.0, 'comment' => 'Not finished'],
            (int) $stayed->getId() => ['done' => 2.0, 'remaining' => null],
        ]);

        $this->client->jsonRequest('POST', '/api/tasks/'.$moved->getId().'/team', ['teamId' => $teamB->getId()]);
        self::assertResponseIsSuccessful();
        self::assertSame($teamB->getId(), $this->storedTaskTeamId($moved));

        return [$teamA, $teamB, $sprint, $moved, $stayed];
    }

    private function assertHistoryUntouched(Sprint $sprint, Team $teamA, Task $moved, Task $stayed): void
    {
        $connection = $this->connection();
        self::assertSame($teamA->getId(), (int) $connection->fetchOne('SELECT team_id FROM sprint WHERE id = ?', [$sprint->getId()]));
        self::assertNotNull($this->occurrenceId($sprint, $moved));
        self::assertNotNull($this->occurrenceId($sprint, $stayed));
        self::assertSame($teamA->getId(), $this->storedTaskTeamId($stayed));
    }

    private function occurrenceId(Sprint $sprint, Task $task): ?int
    {
        $id = $this->connection()->fetchOne(
            'SELECT id FROM sprint_occurrence WHERE sprint_id = ? AND task_id = ?',
            [$sprint->getId(), $task->getId()],
        );

        return false === $id ? null : (int) $id;
    }

    private function storedTaskTeamId(Task $task): int
    {
        return (int) $this->connection()->fetchOne('SELECT team_id FROM task WHERE id = ?', [$task->getId()]);
    }

    /**
     * @param array<mixed> $body
     *
     * @return list<int>
     */
    private function itemTaskIds(array $body): array
    {
        return array_map(static fn (array $item): int => $item['task']['id'], $body['items']);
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

    private function persistTeam(string $name): Team
    {
        $team = new Team('Origin team '.$name.' '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $this->entityManager()->persist($team);
        $this->entityManager()->flush();

        return $team;
    }

    private function persistType(): TaskType
    {
        $type = new TaskType('Origin type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $this->entityManager()->persist($type);
        $this->entityManager()->flush();

        return $type;
    }

    private function persistAssociation(Team $team, TaskType $type): void
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        $type = $em->find(TaskType::class, $type->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired(false);
        $em->persist($association);
        $em->flush();
    }

    private function persistSprint(Team $team): Sprint
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        self::assertNotNull($team);
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$team->getName(), new \DateTimeImmutable('-10 days'));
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

    private function persistTask(Team $team, TaskType $type, string $title, int $position, float $storyPoints, TaskStatus $status): Task
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        $type = $em->find(TaskType::class, $type->getId());
        $creator = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        self::assertNotNull($creator);
        $project = new Project('Origin project '.$this->suffix.' '.bin2hex(random_bytes(3)));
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

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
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
