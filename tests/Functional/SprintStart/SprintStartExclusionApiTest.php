<?php

namespace App\Tests\Functional\SprintStart;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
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
 * TASK 163 (Kanbai.md TASK 049 « une tâche sans valeur doit être exclue du démarrage »): a selected
 * task in violation "missing_required_story_points" is excluded from the start instead of blocking
 * it; a task not Ready for work still refuses the start.
 *
 * - POST /api/teams/{id}/sprint-start-validation: "excludedTaskIds" = the tasks in violation
 *   "missing_required_story_points" (backlog order), excluded from the start whatever their planned
 *   value ("plannedViolation" ignored); "refusedTaskIds" = the tasks in violation
 *   "not_ready_for_work" (backlog order), which refuse the start. "canStart": no refused task, no
 *   plannedViolation among the kept tasks, at least one kept task, and the missing story points
 *   warning confirmed if any. "capacity.plannedStoryPoints" = the planned total of the kept tasks.
 * - POST /api/teams/{id}/sprints: 201 with "taskIds" (the kept tasks, backlog order) and
 *   "excludedTaskIds"; the excluded tasks get no occurrence and stay as they were. A selection
 *   whose tasks are all excluded is refused (422 {"error"}), nothing is written.
 */
final class SprintStartExclusionApiTest extends WebTestCase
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

    public function testATaskWithoutRequiredStoryPointsIsExcludedAndTheSprintStarts(): void
    {
        [$team, $required] = $this->newTeam(true);
        $first = $this->persistTask($team, $required, 0, 5.0);
        $unestimated = $this->persistTask($team, $required, 1, null);
        $third = $this->persistTask($team, $required, 2, 3.0);
        $statusBefore = $this->taskStatus($unestimated);
        $this->loginAs('alice@example.com');
        $payload = ['tasks' => [
            ['taskId' => $first->getId(), 'storyPoints' => 5],
            ['taskId' => $unestimated->getId(), 'storyPoints' => null],
            ['taskId' => $third->getId(), 'storyPoints' => 2],
        ]];

        $validation = $this->post('/api/teams/'.$team->getId().'/sprint-start-validation', $payload);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('missing_required_story_points', $validation['items'][1]['violation']);
        self::assertSame([$unestimated->getId()], $validation['excludedTaskIds']);
        self::assertSame([], $validation['refusedTaskIds']);
        self::assertEquals(7, $validation['capacity']['plannedStoryPoints']);
        self::assertTrue($validation['canStart']);

        $body = $this->post('/api/teams/'.$team->getId().'/sprints', $payload);

        self::assertResponseStatusCodeSame(201);
        self::assertSame([$first->getId(), $third->getId()], $body['taskIds']);
        self::assertSame([$unestimated->getId()], $body['excludedTaskIds']);

        $em = $this->entityManager();
        $em->clear();
        $sprint = $em->find(Sprint::class, $body['id']);
        self::assertNotNull($sprint);
        $occurrences = $this->occurrences()->findBySprint($sprint);
        self::assertCount(2, $occurrences);
        $taskIds = array_map(static fn ($occurrence): ?int => $occurrence->getTask()->getId(), $occurrences);
        sort($taskIds);
        self::assertSame([$first->getId(), $third->getId()], $taskIds);
        // The excluded task stays in the backlog, untouched.
        self::assertSame($statusBefore, $this->taskStatus($unestimated));
    }

    public function testTheInvalidPlannedValueOfAnExcludedTaskIsIgnored(): void
    {
        [$team, $required] = $this->newTeam(true);
        $estimated = $this->persistTask($team, $required, 0, 3.0);
        $unestimated = $this->persistTask($team, $required, 1, null);
        $this->loginAs('alice@example.com');
        // No estimate: a planned 4 exceeds it, but the task is excluded anyway.
        $payload = ['tasks' => [
            ['taskId' => $estimated->getId(), 'storyPoints' => 3],
            ['taskId' => $unestimated->getId(), 'storyPoints' => 4],
        ]];

        $validation = $this->post('/api/teams/'.$team->getId().'/sprint-start-validation', $payload);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('exceeds_estimate', $validation['items'][1]['plannedViolation']);
        self::assertSame([$unestimated->getId()], $validation['excludedTaskIds']);
        self::assertEquals(3, $validation['capacity']['plannedStoryPoints']);
        self::assertTrue($validation['canStart']);

        $body = $this->post('/api/teams/'.$team->getId().'/sprints', $payload);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([$estimated->getId()], $body['taskIds']);
        self::assertSame([$unestimated->getId()], $body['excludedTaskIds']);
    }

    public function testASelectionWhoseTasksAreAllExcludedIsRefused(): void
    {
        [$team, $required] = $this->newTeam(true);
        $unestimated = $this->persistTask($team, $required, 0, null);
        $emptied = $this->persistTask($team, $required, 1, 3.0);
        $this->loginAs('alice@example.com');
        $payload = ['tasks' => [
            ['taskId' => $unestimated->getId(), 'storyPoints' => null],
            ['taskId' => $emptied->getId(), 'storyPoints' => null],
        ], 'confirmMissingStoryPoints' => true];

        $validation = $this->post('/api/teams/'.$team->getId().'/sprint-start-validation', $payload);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$unestimated->getId(), $emptied->getId()], $validation['excludedTaskIds']);
        self::assertFalse($validation['canStart']);

        self::assertArrayHasKey('error', $this->post('/api/teams/'.$team->getId().'/sprints', $payload));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->countSprints($team));
    }

    public function testATaskNotReadyForWorkStillRefusesTheStart(): void
    {
        [$team, $optional] = $this->newTeam(false);
        $ready = $this->persistTask($team, $optional, 0, 3.0);
        $blocked = $this->persistTask($team, $optional, 1, 3.0);
        $this->block($blocked);
        $this->loginAs('alice@example.com');
        $payload = ['tasks' => [
            ['taskId' => $ready->getId(), 'storyPoints' => 3],
            ['taskId' => $blocked->getId(), 'storyPoints' => 3],
        ], 'confirmMissingStoryPoints' => true];

        $validation = $this->post('/api/teams/'.$team->getId().'/sprint-start-validation', $payload);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $validation['excludedTaskIds']);
        self::assertSame([$blocked->getId()], $validation['refusedTaskIds']);
        self::assertFalse($validation['canStart']);

        self::assertArrayHasKey('error', $this->post('/api/teams/'.$team->getId().'/sprints', $payload));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->countSprints($team));
    }

    public function testTheExclusionIsCheckedAgainAtTheRealStart(): void
    {
        [$team, $type] = $this->newTeam(false);
        $first = $this->persistTask($team, $type, 0, 3.0);
        $unestimated = $this->persistTask($team, $type, 1, null);
        $this->loginAs('alice@example.com');
        $payload = ['tasks' => [
            ['taskId' => $first->getId(), 'storyPoints' => 3],
            ['taskId' => $unestimated->getId(), 'storyPoints' => null],
        ], 'confirmMissingStoryPoints' => true];

        $validation = $this->post('/api/teams/'.$team->getId().'/sprint-start-validation', $payload);
        self::assertSame([], $validation['excludedTaskIds']);
        self::assertTrue($validation['canStart']);

        // Story points become required between the validation and the start.
        $em = $this->entityManager();
        $association = $em->getRepository(TeamTaskType::class)->findOneBy(['team' => $team->getId(), 'taskType' => $type->getId()]);
        self::assertNotNull($association);
        $association->changeStoryPointsRequired(true);
        $em->flush();

        $body = $this->post('/api/teams/'.$team->getId().'/sprints', $payload);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([$first->getId()], $body['taskIds']);
        self::assertSame([$unestimated->getId()], $body['excludedTaskIds']);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>
     */
    private function post(string $url, array $payload): array
    {
        $this->client->jsonRequest('POST', $url, $payload);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function taskStatus(Task $task): TaskStatus
    {
        $em = $this->entityManager();
        $em->clear();
        $status = $em->find(Task::class, $task->getId())?->getStatus();
        self::assertNotNull($status);

        return $status;
    }

    private function countSprints(Team $team): int
    {
        return $this->entityManager()->getRepository(Sprint::class)->count(['team' => $team->getId()]);
    }

    private function occurrences(): SprintOccurrenceRepository
    {
        /** @var SprintOccurrenceRepository */
        return static::getContainer()->get(SprintOccurrenceRepository::class);
    }

    /**
     * @return array{Team, TaskType}
     */
    private function newTeam(bool $storyPointsRequired): array
    {
        $em = $this->entityManager();
        $team = new Team('Exclusion team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Exclusion type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired($storyPointsRequired);
        $em->persist($team);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return [$team, $type];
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
        $project = new Project('Exclusion project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task('Exclusion task '.$position, $project, $team, $type, $creator);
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
}
