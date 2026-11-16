<?php

namespace App\Tests\Functional\SprintStartValidation;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 049: validations before the sprint start, POST /api/teams/{id}/sprint-start-validation
 * (authenticated, read only). Logic in App\Service\Sprint\SprintStartValidation, rule in
 * App\Domain\Sprint\SprintStartRule; the rules are read again on each call (inside a
 * transaction, team row locked first), so the result reflects the state at that moment.
 *
 * - Body: {"tasks": [{"taskId": int, "storyPoints": number|null}], "confirmMissingStoryPoints": bool}
 *   "tasks": the selected tasks with their planned story points (values of the preparation step,
 *   null = empty), "confirmMissingStoryPoints": optional strict bool, default false.
 * - 200 {"team": {"id", "name", "archived"}, "items": [{"task": <task JSON>, "estimatedStoryPoints",
 *   "plannedStoryPoints", "storyPointsRequired", "readyForWork", "missingStoryPoints",
 *   "violation": "not_ready_for_work"|"missing_required_story_points"|null,
 *   "plannedViolation": "negative"|"missing"|"exceeds_estimate"|null}] in backlog order,
 *   "missingStoryPoints": {"warning": bool, "taskIds": list<int>, "confirmed": bool},
 *   "excludedTaskIds": list<int>, "refusedTaskIds": list<int>, "canStart": bool}.
 *   storyPointsRequired: rule of the (team, type) association, true without association.
 *   missingStoryPoints (item): estimate or planned value null. warning: at least one task is
 *   without story points while the rules allow it ("taskIds": those tasks, backlog order).
 *   excludedTaskIds (TASK 163): the tasks in violation missing_required_story_points, excluded
 *   from the start; refusedTaskIds: the tasks in violation not_ready_for_work (backlog order).
 *   canStart: no refused task, no plannedViolation among the kept tasks, at least one kept task,
 *   and no warning or confirmed. A confirmation never overrides a violation.
 * - Anonymous: 401. Unknown team: 404 {"error"}. Archived team, a task not in the backlog of the
 *   team (unknown, other team, Done, archived), no task: 422 {"error"}. Team with an active
 *   sprint: 409 {"error"}. Malformed body: 422.
 */
final class SprintStartValidationApiTest extends WebTestCase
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

    public function testAnonymousValidationIsRejected(): void
    {
        $team = $this->newTeam();
        $type = $this->newType($team, false);
        $task = $this->persistTask($team, $type, 0, 3.0);

        $this->validate($team->getId(), ['tasks' => [['taskId' => $task->getId(), 'storyPoints' => 3]]]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testReadyTasksWithStoryPointsCanStart(): void
    {
        $team = $this->newTeam();
        $type = $this->newType($team, true);
        $first = $this->persistTask($team, $type, 0, 3.0);
        $second = $this->persistTask($team, $type, 1, 5.0);
        $this->loginAs('alice@example.com');

        // Sent in another order: the items follow the backlog.
        $body = $this->validate($team->getId(), ['tasks' => [
            ['taskId' => $second->getId(), 'storyPoints' => 4],
            ['taskId' => $first->getId(), 'storyPoints' => 3],
        ]]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $team->getId(), 'name' => $team->getName(), 'archived' => false], $body['team']);
        self::assertSame([$first->getId(), $second->getId()], array_map(static fn (array $item): int => $item['task']['id'], $body['items']));
        $item = $body['items'][1];
        self::assertEquals(5, $item['estimatedStoryPoints']);
        self::assertEquals(4, $item['plannedStoryPoints']);
        self::assertTrue($item['storyPointsRequired']);
        self::assertTrue($item['readyForWork']);
        self::assertFalse($item['missingStoryPoints']);
        self::assertNull($item['violation']);
        self::assertNull($item['plannedViolation']);
        self::assertSame(['warning' => false, 'taskIds' => [], 'confirmed' => false], $body['missingStoryPoints']);
        self::assertSame([], $body['excludedTaskIds']);
        self::assertTrue($body['canStart']);
    }

    public function testATaskNotReadyForWorkCannotStart(): void
    {
        $team = $this->newTeam();
        $type = $this->newType($team, false);
        $ready = $this->persistTask($team, $type, 0, 3.0);
        $blocked = $this->persistTask($team, $type, 1, 3.0);
        $this->block($blocked);
        $this->loginAs('alice@example.com');

        $body = $this->validate($team->getId(), ['tasks' => [
            ['taskId' => $ready->getId(), 'storyPoints' => 3],
            ['taskId' => $blocked->getId(), 'storyPoints' => 3],
        ], 'confirmMissingStoryPoints' => true]);

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($body['items'][0]['readyForWork']);
        self::assertFalse($body['items'][1]['readyForWork']);
        self::assertSame('not_ready_for_work', $body['items'][1]['violation']);
        self::assertSame([], $body['excludedTaskIds']);
        self::assertSame([$blocked->getId()], $body['refusedTaskIds']);
        self::assertFalse($body['canStart']);
    }

    public function testMissingApprovalsMakeATaskNotReady(): void
    {
        $team = $this->newTeam();
        $type = $this->newType($team, false, 1);
        $task = $this->persistTask($team, $type, 0, 3.0);
        $this->loginAs('alice@example.com');

        $body = $this->validate($team->getId(), ['tasks' => [['taskId' => $task->getId(), 'storyPoints' => 3]]]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('not_ready_for_work', $body['items'][0]['violation']);
        self::assertFalse($body['canStart']);
    }

    public function testRequiredStoryPointsExcludeTheTaskDespiteAConfirmation(): void
    {
        $team = $this->newTeam();
        $required = $this->newType($team, true);
        $estimatedTask = $this->persistTask($team, $required, 0, 5.0);
        $unestimatedTask = $this->persistTask($team, $required, 1, null);
        $this->loginAs('alice@example.com');

        $body = $this->validate($team->getId(), ['tasks' => [
            ['taskId' => $estimatedTask->getId(), 'storyPoints' => null],
            ['taskId' => $unestimatedTask->getId(), 'storyPoints' => 0],
        ], 'confirmMissingStoryPoints' => true]);

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($body['items'][0]['missingStoryPoints']);
        self::assertSame('missing_required_story_points', $body['items'][0]['violation']);
        self::assertSame('missing', $body['items'][0]['plannedViolation']);
        // No estimate: a planned 0 is a valid planned value, but the task has no story points.
        self::assertTrue($body['items'][1]['missingStoryPoints']);
        self::assertSame('missing_required_story_points', $body['items'][1]['violation']);
        self::assertNull($body['items'][1]['plannedViolation']);
        self::assertSame([$estimatedTask->getId(), $unestimatedTask->getId()], $body['excludedTaskIds']);
        // Required: not a warning.
        self::assertFalse($body['missingStoryPoints']['warning']);
        self::assertSame([], $body['missingStoryPoints']['taskIds']);
        self::assertFalse($body['canStart']);
    }

    public function testAllowedMissingStoryPointsWarnAndRequireConfirmation(): void
    {
        $team = $this->newTeam();
        $optional = $this->newType($team, false);
        $required = $this->newType($team, true);
        $unestimated = $this->persistTask($team, $optional, 0, null);
        $estimated = $this->persistTask($team, $required, 1, 2.0);
        $emptied = $this->persistTask($team, $optional, 2, 4.0);
        $this->loginAs('alice@example.com');

        $payload = ['tasks' => [
            ['taskId' => $unestimated->getId(), 'storyPoints' => null],
            ['taskId' => $estimated->getId(), 'storyPoints' => 2],
            ['taskId' => $emptied->getId(), 'storyPoints' => null],
        ]];
        $body = $this->validate($team->getId(), $payload);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([true, false, true], array_map(static fn (array $item): bool => $item['missingStoryPoints'], $body['items']));
        self::assertSame([null, null, null], array_map(static fn (array $item): ?string => $item['violation'], $body['items']));
        self::assertSame([], $body['excludedTaskIds']);
        self::assertSame(['warning' => true, 'taskIds' => [$unestimated->getId(), $emptied->getId()], 'confirmed' => false], $body['missingStoryPoints']);
        self::assertFalse($body['canStart']);

        $body = $this->validate($team->getId(), [...$payload, 'confirmMissingStoryPoints' => true]);

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($body['missingStoryPoints']['warning']);
        self::assertTrue($body['missingStoryPoints']['confirmed']);
        self::assertTrue($body['canStart']);
    }

    public function testAnInvalidPlannedValuePreventsTheStart(): void
    {
        $team = $this->newTeam();
        $type = $this->newType($team, false);
        $task = $this->persistTask($team, $type, 0, 3.0);
        $this->loginAs('alice@example.com');

        $body = $this->validate($team->getId(), ['tasks' => [['taskId' => $task->getId(), 'storyPoints' => 4]], 'confirmMissingStoryPoints' => true]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('exceeds_estimate', $body['items'][0]['plannedViolation']);
        self::assertNull($body['items'][0]['violation']);
        self::assertFalse($body['canStart']);
    }

    public function testTheRulesAreReadAgainOnEachCall(): void
    {
        $team = $this->newTeam();
        $type = $this->newType($team, false);
        $task = $this->persistTask($team, $type, 0, null);
        $payload = ['tasks' => [['taskId' => $task->getId(), 'storyPoints' => null]], 'confirmMissingStoryPoints' => true];
        $this->loginAs('alice@example.com');

        $body = $this->validate($team->getId(), $payload);
        self::assertTrue($body['canStart']);

        // Story points become required after the preparation: the task is now excluded.
        $em = $this->entityManager();
        $association = $em->getRepository(TeamTaskType::class)->findOneBy(['team' => $team->getId(), 'taskType' => $type->getId()]);
        self::assertNotNull($association);
        $association->changeStoryPointsRequired(true);
        $em->flush();

        $body = $this->validate($team->getId(), $payload);
        self::assertSame('missing_required_story_points', $body['items'][0]['violation']);
        self::assertFalse($body['canStart']);

        // Back to optional, but the task got blocked meanwhile.
        $em = $this->entityManager();
        $association = $em->getRepository(TeamTaskType::class)->findOneBy(['team' => $team->getId(), 'taskType' => $type->getId()]);
        self::assertNotNull($association);
        $association->changeStoryPointsRequired(false);
        $em->flush();
        $this->block($task);

        $body = $this->validate($team->getId(), $payload);
        self::assertSame('not_ready_for_work', $body['items'][0]['violation']);
        self::assertFalse($body['canStart']);
    }

    public function testATaskOutsideTheBacklogOfTheTeamIsRefused(): void
    {
        $team = $this->newTeam();
        $type = $this->newType($team, false);
        $task = $this->persistTask($team, $type, 0, 3.0);
        $otherTeam = $this->newTeam();
        $otherType = $this->newType($otherTeam, false);
        $foreign = $this->persistTask($otherTeam, $otherType, 0, 3.0);
        $done = $this->persistTask($team, $type, 1, 3.0);
        $archived = $this->persistTask($team, $type, 2, 3.0);
        $em = $this->entityManager();
        $em->find(Task::class, $done->getId())?->moveToStatus(TaskStatus::Done);
        $em->find(Task::class, $archived->getId())?->archive();
        $em->flush();
        $this->loginAs('alice@example.com');

        foreach ([$foreign->getId(), $done->getId(), $archived->getId(), 999999999] as $taskId) {
            $body = $this->validate($team->getId(), ['tasks' => [
                ['taskId' => $task->getId(), 'storyPoints' => 3],
                ['taskId' => $taskId, 'storyPoints' => 3],
            ]]);
            self::assertResponseStatusCodeSame(422);
            self::assertArrayHasKey('error', $body);
        }
    }

    public function testTeamAndBodyErrors(): void
    {
        $team = $this->newTeam();
        $type = $this->newType($team, false);
        $task = $this->persistTask($team, $type, 0, 3.0);
        $payload = ['tasks' => [['taskId' => $task->getId(), 'storyPoints' => 3]]];
        $this->loginAs('alice@example.com');

        self::assertArrayHasKey('error', $this->validate(999999999, $payload));
        self::assertResponseStatusCodeSame(404);

        self::assertArrayHasKey('error', $this->validate($team->getId(), ['tasks' => []]));
        self::assertResponseStatusCodeSame(422);

        $this->validate($team->getId(), [...$payload, 'confirmMissingStoryPoints' => 'yes']);
        self::assertResponseStatusCodeSame(422);

        $this->validate($team->getId(), ['tasks' => [['storyPoints' => 3]]]);
        self::assertResponseStatusCodeSame(422);

        $em = $this->entityManager();
        $managedTeam = $em->find(Team::class, $team->getId());
        self::assertNotNull($managedTeam);
        $em->persist(new Sprint($managedTeam, 1, 'Sprint 1 - '.$managedTeam->getName(), new \DateTimeImmutable('-1 day')));
        $em->flush();
        self::assertArrayHasKey('error', $this->validate($team->getId(), $payload));
        self::assertResponseStatusCodeSame(409);
    }

    public function testAnArchivedTeamIsRefused(): void
    {
        $team = $this->newTeam();
        $type = $this->newType($team, false);
        $task = $this->persistTask($team, $type, 0, 3.0);
        $em = $this->entityManager();
        $em->find(Team::class, $team->getId())?->archive();
        $em->flush();
        $this->loginAs('alice@example.com');

        self::assertArrayHasKey('error', $this->validate($team->getId(), ['tasks' => [['taskId' => $task->getId(), 'storyPoints' => 3]]]));
        self::assertResponseStatusCodeSame(422);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>
     */
    private function validate(int $teamId, array $payload): array
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$teamId.'/sprint-start-validation', $payload);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    private function newTeam(): Team
    {
        $em = $this->entityManager();
        $team = new Team('Start team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $em->persist($team);
        $em->flush();

        return $team;
    }

    private function newType(Team $team, bool $storyPointsRequired, int $requiredApprovals = 0): TaskType
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        self::assertNotNull($team);
        $type = new TaskType('Start type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $association->changeStoryPointsRequired($storyPointsRequired);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return $type;
    }

    private function persistTask(Team $team, TaskType $type, int $position, ?float $storyPoints): Task
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        $type = $em->find(TaskType::class, $type->getId());
        $creator = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        self::assertNotNull($creator);
        $project = new Project('Start project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task('Start task '.$position, $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
        $task->setStoryPoints($storyPoints);
        $em->persist($project);
        $em->persist($task);
        $em->flush();

        return $task;
    }

    private function block(Task $task): void
    {
        $em = $this->entityManager();
        $task = $em->find(Task::class, $task->getId());
        $developer = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($task);
        self::assertNotNull($developer);
        $em->persist($task->block($developer, 'Waiting for something'));
        $em->flush();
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
