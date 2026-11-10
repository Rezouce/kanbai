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
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 141: the meeting view (GET /api/sprints/{id}/meeting-report) shows the expected status
 * computed at sprint start by ExpectedStatus::forPlanned():
 * - forecast and total known: in_progress when forecast < total, done otherwise (non-regression);
 * - no forecast and no estimated total (task without story points, allowed by the type/team
 *   rule): in_progress (was done before TASK 141);
 * - no forecast but an estimated total: done;
 * - a task added during the sprint: not_planned.
 */
final class MeetingReportExpectedStatusApiTest extends WebTestCase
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

    public function testMeetingViewShowsTheExpectedStatusOfEachPlanningCase(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, '-10 days');

        $partial = $this->persistTask($team, $type, 'Forecast below total', 0, 5.0);
        $this->persistPlanned($sprint, $partial, 2.0);

        $whole = $this->persistTask($team, $type, 'Forecast equal to total', 1, 3.0);
        $this->persistPlanned($sprint, $whole, 3.0);

        $noPoints = $this->persistTask($team, $type, 'No story points', 2, null);
        $this->persistPlanned($sprint, $noPoints, null);

        $noForecast = $this->persistTask($team, $type, 'Estimated without forecast', 3, 5.0);
        $this->persistPlanned($sprint, $noForecast, null);

        $added = $this->persistTask($team, $type, 'Added later', 4, null);
        $this->persistAdded($sprint, $added);

        $this->close($team, [
            (int) $partial->getId() => ['done' => 5.0, 'remaining' => null, 'comment' => 'Finished the whole task'],
            (int) $whole->getId() => ['done' => 3.0, 'remaining' => null],
            (int) $noPoints->getId() => ['done' => 0.0, 'remaining' => null],
            (int) $noForecast->getId() => ['done' => 5.0, 'remaining' => null],
            (int) $added->getId() => ['done' => 0.0, 'remaining' => null],
        ]);

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId().'/meeting-report');

        self::assertResponseIsSuccessful();
        $rows = $this->responseJson()['rows'];
        self::assertSame(
            ['Forecast below total', 'Forecast equal to total', 'No story points', 'Estimated without forecast', 'Added later'],
            array_column($rows, 'title'),
        );
        [$partialRow, $wholeRow, $noPointsRow, $noForecastRow, $addedRow] = $rows;

        // Non-regression (TASK 058).
        self::assertSame('in_progress', $partialRow['expectedStatus']);
        self::assertSame('done', $wholeRow['expectedStatus']);
        self::assertSame('not_planned', $addedRow['expectedStatus']);

        // TASK 141: no forecast and no estimated total -> in_progress, no longer done.
        self::assertSame('in_progress', $noPointsRow['expectedStatus']);
        self::assertNull($noPointsRow['storyPoints']['planned']);
        self::assertNull($noPointsRow['storyPoints']['initialTotal']);

        // TASK 141: no forecast but an estimated total -> done.
        self::assertSame('done', $noForecastRow['expectedStatus']);
        self::assertNull($noForecastRow['storyPoints']['planned']);
        self::assertEquals(5.0, $noForecastRow['storyPoints']['initialTotal']);
    }

    public function testFilteredRowOfATaskWithoutStoryPointsKeepsItsExpectedStatus(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, '-10 days');

        $noPoints = $this->persistTask($team, $type, 'No story points', 0, null);
        $this->persistPlanned($sprint, $noPoints, null);
        $this->close($team, [(int) $noPoints->getId() => ['done' => 0.0, 'remaining' => null]]);

        // The status filter applies to the current status (Done), not to the expected one.
        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId().'/meeting-report?status=done');

        self::assertResponseIsSuccessful();
        $rows = $this->responseJson()['rows'];
        self::assertSame(['No story points'], array_column($rows, 'title'));
        self::assertSame('in_progress', $rows[0]['expectedStatus']);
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
        $team = new Team('Expected status team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Expected status type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        // Story points are optional for this type/team: a task may have none.
        $association->changeStoryPointsRequired(false);
        $em->persist($team);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return [$team, $type];
    }

    private function persistSprint(Team $team, string $startedAt): Sprint
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        self::assertNotNull($team);
        $sprint = new Sprint($team, 1, 'Sprint 1 - '.$team->getName(), new \DateTimeImmutable($startedAt));
        $em->persist($sprint);
        $em->flush();

        return $sprint;
    }

    /**
     * Same factory as the sprint start (SprintStart): the expected status is computed here.
     */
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
     * The task is Done at closing time, so no remaining story points are needed.
     */
    private function persistTask(Team $team, TaskType $type, string $title, int $position, ?float $storyPoints): Task
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        $type = $em->find(TaskType::class, $type->getId());
        $creator = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        self::assertNotNull($creator);
        $project = new Project('Expected status project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task($title, $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
        $task->setStoryPoints($storyPoints);
        $task->moveToStatus(TaskStatus::Done);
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
