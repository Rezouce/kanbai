<?php

namespace App\Tests\Functional\SprintClosingPreparation;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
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
 * TASK 052: preparation of the sprint closing (first click on "Terminer sprint"), authenticated,
 * read only (nothing is written: the closing data is stored by TASK 053/054). Logic in
 * App\Service\Sprint\SprintClosingPreparation, rules in App\Domain\Sprint\SprintClosingRule.
 *
 * GET /api/teams/{id}/active-sprint/closing
 * - 200 {"team": {"id", "name", "archived"}, "sprint": {"id", "number", "name"}, "items": [{"task":
 *   task JSON (TaskViewFactory: title, status = current status, assignees...),
 *   "plannedStoryPoints", "initialTotalStoryPoints", "addedAfterStart"}]}: only the tasks of the
 *   active sprint of the team, in the order they entered it (SprintOccurrenceRepository::findBySprint()).
 *   plannedStoryPoints / initialTotalStoryPoints are the occurrence snapshot (not the current
 *   story points of the task).
 *
 * POST /api/teams/{id}/active-sprint/closing-validation
 * - Body {"tasks": [{"taskId": int, "doneStoryPoints": ?number, "remainingStoryPoints": ?number}]}.
 *   A task of the sprint missing from the body counts as both values empty.
 * - 200 {"items": [{"task", "plannedStoryPoints", "initialTotalStoryPoints", "addedAfterStart",
 *   "doneStoryPoints", "remainingStoryPoints", "revisedTotalStoryPoints", "violations": [string]}],
 *   "canClose": bool}: same order as GET; the status checked is the current task status;
 *   violations as SprintClosingRule::check(); revisedTotalStoryPoints = SprintClosingRule::revisedTotal();
 *   canClose = no item has a violation. Invalid entries are still 200.
 *
 * Both: anonymous 401; unknown team 404 {"error"}; team without active sprint 409 {"error"}.
 * POST only: a taskId not in the active sprint of the team 422 {"error"}; malformed body (missing
 * or non-integer taskId, non-numeric value) 422.
 */
final class SprintClosingPreparationApiTest extends WebTestCase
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
        [$team] = $this->newTeam();
        $this->persistSprint($team, false);

        $this->client->jsonRequest('GET', '/api/teams/'.$team->getId().'/active-sprint/closing');
        self::assertResponseStatusCodeSame(401);

        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/active-sprint/closing-validation', ['tasks' => []]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testListsOnlyTheTasksOfTheActiveSprintWithTheirInitialValues(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $closed = $this->persistSprint($team, true, 1);
        $sprint = $this->persistSprint($team, false, 2);

        $planned = $this->persistTask($team, $type, 'Planned', 0, 5.0, TaskStatus::InProgress);
        $this->assign($planned, $this->alice);
        $this->persistOccurrence(SprintOccurrence::planned(...), $sprint, $planned, 3.0);
        $done = $this->persistTask($team, $type, 'Done', 1, 2.0, TaskStatus::Done);
        $this->persistOccurrence(SprintOccurrence::planned(...), $sprint, $done, 2.0);
        $notPlanned = $this->persistTask($team, $type, 'Not planned', 2, null, TaskStatus::ToDo);
        $this->persistOccurrence(fn (Sprint $s, Task $t): SprintOccurrence => SprintOccurrence::addedDuringSprint($s, $t), $sprint, $notPlanned, null);

        // Not in the active sprint: backlog only, previous sprint only, active sprint of another team.
        $this->persistTask($team, $type, 'Backlog', 3, 1.0);
        $previous = $this->persistTask($team, $type, 'Previous', 4, 1.0, TaskStatus::InProgress);
        $this->persistOccurrence(SprintOccurrence::planned(...), $closed, $previous, 1.0);
        [$otherTeam, $otherType] = $this->newTeam();
        $otherSprint = $this->persistSprint($otherTeam, false);
        $foreign = $this->persistTask($otherTeam, $otherType, 'Foreign', 0, 1.0);
        $this->persistOccurrence(SprintOccurrence::planned(...), $otherSprint, $foreign, 1.0);

        // The estimate changes during the sprint: the initial total stays the snapshot.
        $em = $this->entityManager();
        $this->reloadTask($planned)->setStoryPoints(8.0);
        $em->flush();

        $body = $this->get($team->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(['id' => $team->getId(), 'name' => $team->getName(), 'archived' => false], $body['team']);
        self::assertSame(['id' => $sprint->getId(), 'number' => 2, 'name' => $sprint->getName()], $body['sprint']);
        self::assertSame([$planned->getId(), $done->getId(), $notPlanned->getId()], array_map(static fn (array $item): int => $item['task']['id'], $body['items']));

        [$first, $second, $third] = $body['items'];
        self::assertSame('Planned', $first['task']['title']);
        self::assertSame('in_progress', $first['task']['status']);
        self::assertSame(['Alice'], array_map(static fn (array $assignee): string => $assignee['name'], $first['task']['assignees']));
        self::assertEquals(8.0, $first['task']['storyPoints']);
        self::assertEquals(3.0, $first['plannedStoryPoints']);
        self::assertEquals(5.0, $first['initialTotalStoryPoints']);
        self::assertFalse($first['addedAfterStart']);

        self::assertSame('done', $second['task']['status']);
        self::assertSame([], $second['task']['assignees']);
        self::assertEquals(2.0, $second['plannedStoryPoints']);
        self::assertEquals(2.0, $second['initialTotalStoryPoints']);

        self::assertSame('todo', $third['task']['status']);
        self::assertNull($third['plannedStoryPoints']);
        self::assertNull($third['initialTotalStoryPoints']);
        self::assertTrue($third['addedAfterStart']);
    }

    public function testValidatesTheEnteredValues(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();
        $sprint = $this->persistSprint($team, false);
        $inProgress = $this->persistTask($team, $type, 'In progress', 0, 5.0, TaskStatus::InProgress);
        $this->persistOccurrence(SprintOccurrence::planned(...), $sprint, $inProgress, 3.0);
        $done = $this->persistTask($team, $type, 'Done', 1, 2.0, TaskStatus::Done);
        $this->persistOccurrence(SprintOccurrence::planned(...), $sprint, $done, 2.0);
        $withoutEstimate = $this->persistTask($team, $type, 'No estimate', 2, null, TaskStatus::ToDo);
        $this->persistOccurrence(fn (Sprint $s, Task $t): SprintOccurrence => SprintOccurrence::addedDuringSprint($s, $t), $sprint, $withoutEstimate, null);

        // Valid: 0 done allowed, values above the initial total allowed, Done with 0 remaining.
        $body = $this->validate($team->getId(), [
            ['taskId' => $done->getId(), 'doneStoryPoints' => 4, 'remainingStoryPoints' => 0, 'comment' => 'More work'],
            ['taskId' => $inProgress->getId(), 'doneStoryPoints' => 0, 'remainingStoryPoints' => 7.5, 'comment' => 'Bigger'],
            ['taskId' => $withoutEstimate->getId(), 'doneStoryPoints' => 1, 'remainingStoryPoints' => 2, 'comment' => 'Not estimated'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertTrue($body['canClose']);
        self::assertSame([$inProgress->getId(), $done->getId(), $withoutEstimate->getId()], array_map(static fn (array $item): int => $item['task']['id'], $body['items']));
        [$first, $second, $third] = $body['items'];
        self::assertEquals(0.0, $first['doneStoryPoints']);
        self::assertEquals(7.5, $first['remainingStoryPoints']);
        self::assertEquals(7.5, $first['revisedTotalStoryPoints']);
        self::assertEquals(3.0, $first['plannedStoryPoints']);
        self::assertEquals(5.0, $first['initialTotalStoryPoints']);
        self::assertSame([], $first['violations']);
        self::assertEquals(4.0, $second['revisedTotalStoryPoints']);
        self::assertSame([], $second['violations']);
        self::assertEquals(3.0, $third['revisedTotalStoryPoints']);
        self::assertNull($third['initialTotalStoryPoints']);
        self::assertSame([], $third['violations']);

        // Invalid: remaining 0 on a task not Done, remaining > 0 on a Done task, a task missing.
        $body = $this->validate($team->getId(), [
            ['taskId' => $inProgress->getId(), 'doneStoryPoints' => 2, 'remainingStoryPoints' => 0],
            ['taskId' => $done->getId(), 'doneStoryPoints' => 2, 'remainingStoryPoints' => 1],
        ]);

        self::assertResponseIsSuccessful();
        self::assertFalse($body['canClose']);
        [$first, $second, $third] = $body['items'];
        // TASK 053: the totals changed without comment.
        self::assertSame(['remaining_story_points_not_positive', 'comment_required'], $first['violations']);
        self::assertEquals(2.0, $first['revisedTotalStoryPoints']);
        self::assertSame(['remaining_story_points_not_zero', 'comment_required'], $second['violations']);
        self::assertSame(['done_story_points_required', 'remaining_story_points_required'], $third['violations']);
        self::assertNull($third['doneStoryPoints']);
        self::assertNull($third['remainingStoryPoints']);
        self::assertNull($third['revisedTotalStoryPoints']);

        // Read only: nothing recorded on the occurrences.
        $this->entityManager()->clear();
        $reloadedSprint = $this->entityManager()->find(Sprint::class, $sprint->getId());
        self::assertNotNull($reloadedSprint);
        foreach ($this->occurrences()->findBySprint($reloadedSprint) as $occurrence) {
            self::assertNull($occurrence->getDoneStoryPoints());
            self::assertNull($occurrence->getRevisedRemainingStoryPoints());
            self::assertNull($occurrence->getStatusAtEnd());
        }
        self::assertTrue($reloadedSprint->isActive());
    }

    public function testTeamTaskAndBodyErrors(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam();

        $body = $this->get(999999999);
        self::assertResponseStatusCodeSame(404);
        self::assertIsString($body['error']);
        $body = $this->validate(999999999, []);
        self::assertResponseStatusCodeSame(404);
        self::assertIsString($body['error']);

        $body = $this->get($team->getId());
        self::assertResponseStatusCodeSame(409);
        self::assertIsString($body['error']);
        $body = $this->validate($team->getId(), []);
        self::assertResponseStatusCodeSame(409);
        self::assertIsString($body['error']);

        $sprint = $this->persistSprint($team, false);
        $inSprint = $this->persistTask($team, $type, 'In sprint', 0, 1.0, TaskStatus::InProgress);
        $this->persistOccurrence(SprintOccurrence::planned(...), $sprint, $inSprint, 1.0);
        $backlog = $this->persistTask($team, $type, 'Backlog', 1, 1.0);

        $body = $this->validate($team->getId(), [['taskId' => $backlog->getId(), 'doneStoryPoints' => 1, 'remainingStoryPoints' => 1]]);
        self::assertResponseStatusCodeSame(422);
        self::assertIsString($body['error']);
        $this->validate($team->getId(), [['taskId' => 999999999, 'doneStoryPoints' => 1, 'remainingStoryPoints' => 1]]);
        self::assertResponseStatusCodeSame(422);

        $this->validate($team->getId(), [['doneStoryPoints' => 1, 'remainingStoryPoints' => 1]]);
        self::assertResponseStatusCodeSame(422);
        $this->validate($team->getId(), [['taskId' => 'abc', 'doneStoryPoints' => 1, 'remainingStoryPoints' => 1]]);
        self::assertResponseStatusCodeSame(422);
        $this->validate($team->getId(), [['taskId' => $inSprint->getId(), 'doneStoryPoints' => 'abc', 'remainingStoryPoints' => 1]]);
        self::assertResponseStatusCodeSame(422);

        $body = $this->validate($team->getId(), []);
        self::assertResponseIsSuccessful();
        self::assertFalse($body['canClose']);
        self::assertSame(['done_story_points_required', 'remaining_story_points_required'], $body['items'][0]['violations']);
    }

    /**
     * @return array<mixed>
     */
    private function get(?int $teamId): array
    {
        $this->client->jsonRequest('GET', '/api/teams/'.$teamId.'/active-sprint/closing');
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    /**
     * @param list<array<string, mixed>> $tasks
     *
     * @return array<mixed>
     */
    private function validate(?int $teamId, array $tasks): array
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$teamId.'/active-sprint/closing-validation', ['tasks' => $tasks]);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    private function occurrences(): SprintOccurrenceRepository
    {
        /** @var SprintOccurrenceRepository */
        return static::getContainer()->get(SprintOccurrenceRepository::class);
    }

    private function reloadTask(Task $task): Task
    {
        $reloaded = $this->entityManager()->find(Task::class, $task->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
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

    private function persistSprint(Team $team, bool $closed, int $number = 1): Sprint
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        self::assertNotNull($team);
        $sprint = new Sprint($team, $number, 'Sprint '.$number.' - '.$team->getName(), new \DateTimeImmutable('-'.(10 - $number).' days'));
        if ($closed) {
            $sprint->close(new \DateTimeImmutable('-'.(9 - $number).' days'));
        }
        $em->persist($sprint);
        $em->flush();

        return $sprint;
    }

    /**
     * @param callable(Sprint, Task, ?float): SprintOccurrence $factory
     */
    private function persistOccurrence(callable $factory, Sprint $sprint, Task $task, ?float $planned): void
    {
        $em = $this->entityManager();
        $sprint = $em->find(Sprint::class, $sprint->getId());
        self::assertNotNull($sprint);
        $em->persist($factory($sprint, $this->reloadTask($task), $planned));
        $em->flush();
    }

    private function assign(Task $task, Developer $developer): void
    {
        $em = $this->entityManager();
        $developer = $em->find(Developer::class, $developer->getId());
        self::assertNotNull($developer);
        $this->reloadTask($task)->assign($developer);
        $em->flush();
    }

    private function persistTask(Team $team, TaskType $type, string $title, int $position, ?float $storyPoints, TaskStatus $status = TaskStatus::ToDo): Task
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
