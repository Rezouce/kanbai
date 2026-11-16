<?php

namespace App\Tests\Functional\SprintClosing;

use App\Domain\Task\TaskStatus;
use App\Entity\Approval;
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
 * TASK 159 (decision (a), Kanbai.md §15): at the definitive closing (POST
 * /api/teams/{id}/active-sprint/closing), the estimated story points of every task that is not
 * Done take the value of its revised remaining story points. This automatic update is not a
 * content modification: the approvals are kept, so the task stays Ready for work and the
 * preparation of the next sprint prefills the remaining points. The frozen values of the closed
 * occurrence (initial total, planned) are unchanged; a Done task keeps its estimate.
 */
final class SprintClosingRemainingCarryOverApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;
    private Developer $alice;
    private Developer $bob;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->register('alice@example.com', 'Alice');
        $this->bob = $this->register('bob@example.com', 'Bob');
        $this->loginAs('alice@example.com');
    }

    public function testRemainingStoryPointsAreCarriedOverWithoutResettingApprovals(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $task = $this->persistTask($team, $type, 'Partly done', 0, 8.0, TaskStatus::InProgress);
        $occurrenceId = $this->persistOccurrence($sprint, $task, 8.0);

        $this->close((int) $team->getId(), [[
            'taskId' => $task->getId(),
            'doneStoryPoints' => 5,
            'remainingStoryPoints' => 3,
            'comment' => 'Three points left',
        ]]);
        self::assertResponseIsSuccessful();

        $em = $this->entityManager();
        $em->clear();
        $reloaded = $em->find(Task::class, $task->getId());
        self::assertNotNull($reloaded);
        self::assertSame(3.0, $reloaded->getStoryPoints());
        self::assertSame(1, $reloaded->countApprovals());

        // The closed occurrence keeps its frozen values.
        $occurrence = $em->find(SprintOccurrence::class, $occurrenceId);
        self::assertNotNull($occurrence);
        self::assertSame(8.0, $occurrence->getInitialTotalStoryPoints());
        self::assertSame(8.0, $occurrence->getPlannedStoryPoints());
        self::assertSame(5.0, $occurrence->getDoneStoryPoints());
        self::assertSame(3.0, $occurrence->getRevisedRemainingStoryPoints());

        $this->client->jsonRequest('GET', '/api/sprints/'.$sprint->getId());
        self::assertResponseIsSuccessful();
        $item = $this->responseJson()['items'][0];
        self::assertEquals(8.0, $item['occurrence']['initialTotalStoryPoints']);
        self::assertEquals(8.0, $item['occurrence']['plannedStoryPoints']);
        self::assertEquals(3.0, $item['task']['storyPoints']);

        // Still Ready for work (the bound must be), prefilled and capped with the remaining points.
        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/sprint-preparation', ['boundTaskId' => $task->getId()]);
        self::assertResponseIsSuccessful();
        $body = $this->responseJson();
        self::assertCount(1, $body['items']);
        self::assertSame($task->getId(), $body['items'][0]['task']['id']);
        self::assertEquals(3.0, $body['items'][0]['estimatedStoryPoints']);
        self::assertEquals(3.0, $body['items'][0]['plannedStoryPoints']);
        self::assertEquals(3.0, $body['totalPlannedStoryPoints']);
    }

    public function testDoneTaskKeepsItsEstimate(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $task = $this->persistTask($team, $type, 'Finished', 0, 8.0, TaskStatus::Done);
        $this->persistOccurrence($sprint, $task, 8.0);

        $this->close((int) $team->getId(), [[
            'taskId' => $task->getId(),
            'doneStoryPoints' => 5,
            'remainingStoryPoints' => 0,
            'comment' => 'Simpler than estimated',
        ]]);
        self::assertResponseIsSuccessful();

        $em = $this->entityManager();
        $em->clear();
        $reloaded = $em->find(Task::class, $task->getId());
        self::assertNotNull($reloaded);
        self::assertSame(8.0, $reloaded->getStoryPoints());
    }

    public function testRefusedClosingLeavesTheEstimateUntouched(): void
    {
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team);
        $task = $this->persistTask($team, $type, 'Uncommented', 0, 8.0, TaskStatus::InProgress);
        $this->persistOccurrence($sprint, $task, 8.0);

        // Modified values without the required comment: refused, nothing written.
        $this->close((int) $team->getId(), [['taskId' => $task->getId(), 'doneStoryPoints' => 5, 'remainingStoryPoints' => 3]]);
        self::assertResponseStatusCodeSame(422);

        $em = $this->entityManager();
        $em->clear();
        self::assertSame(8.0, $em->find(Task::class, $task->getId())?->getStoryPoints());
        self::assertTrue($em->find(Sprint::class, $sprint->getId())?->isActive());
    }

    /**
     * @param list<array<string, mixed>> $tasks
     */
    private function close(int $teamId, array $tasks): void
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$teamId.'/active-sprint/closing', ['tasks' => $tasks, 'confirmed' => true]);
    }

    /**
     * One required approval, story points not required.
     *
     * @return array{Team, TaskType}
     */
    private function newTeam(): array
    {
        $em = $this->entityManager();
        $team = new Team('Carry team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Carry type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(1);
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

    private function persistOccurrence(Sprint $sprint, Task $task, ?float $planned): int
    {
        $em = $this->entityManager();
        $sprint = $em->find(Sprint::class, $sprint->getId());
        $task = $em->find(Task::class, $task->getId());
        self::assertNotNull($sprint);
        self::assertNotNull($task);
        $occurrence = SprintOccurrence::planned($sprint, $task, $planned);
        $em->persist($occurrence);
        $em->flush();

        return (int) $occurrence->getId();
    }

    /**
     * Created by Alice, approved by Bob (Ready for work).
     */
    private function persistTask(Team $team, TaskType $type, string $title, int $position, ?float $storyPoints, TaskStatus $status): Task
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        $type = $em->find(TaskType::class, $type->getId());
        $creator = $em->find(Developer::class, $this->alice->getId());
        $approver = $em->find(Developer::class, $this->bob->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        self::assertNotNull($creator);
        self::assertNotNull($approver);
        $project = new Project('Carry project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task($title, $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
        $task->setStoryPoints($storyPoints);
        $task->moveToStatus($status);
        $em->persist($project);
        $em->persist($task);
        $em->persist(new Approval($task, $approver, new \DateTimeImmutable()));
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
