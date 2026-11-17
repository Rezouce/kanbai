<?php

namespace App\Tests\Functional\SprintTaskAddition;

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
 * TASK 051: adding a task to the active sprint of a team, POST /api/teams/{id}/active-sprint/tasks
 * (authenticated). Logic in App\Service\Sprint\SprintTaskAddition.
 *
 * - Body: {"taskId": int}.
 * - 201 {"sprintId": int, "taskId": int, "addedAfterStart": true, "expectedStatus": "not_planned",
 *   "status": the task status once in the sprint ("todo" for a task that never took part in a
 *   sprint, else unchanged)}.
 * - Anonymous: 401. Unknown team: 404 {"error"}. Team without active sprint: 409 {"error"}.
 *   Archived team or task not in the backlog of the team (unknown, other team, Done, archived):
 *   422 {"error"}. Addition refused by App\Domain\Sprint\SprintTaskAdditionRule: 422 {"error",
 *   "violation": "already_in_sprint" | "blocked" | "not_ready_for_work" |
 *   "missing_required_story_points"}. Malformed body (missing or non-integer taskId): 422.
 *   Nothing is written on error.
 */
final class SprintTaskAdditionApiTest extends WebTestCase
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

    public function testAnonymousAdditionIsRejected(): void
    {
        [$team, $type] = $this->newTeam(false, 0);
        $this->persistSprint($team, false);
        $task = $this->persistTask($team, $type, 0, 3.0);

        $this->add($team->getId(), ['taskId' => $task->getId()]);

        self::assertResponseStatusCodeSame(401);
        self::assertFalse($this->occurrences()->hasParticipatedInASprint($this->reloadTask($task)));
    }

    public function testAddsTheTaskAsNotPlanned(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam(true, 0);
        $sprint = $this->persistSprint($team, false);
        $task = $this->persistTask($team, $type, 3, 2.0, TaskStatus::InProgress);

        $body = $this->add($team->getId(), ['taskId' => $task->getId()]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame([
            'sprintId' => $sprint->getId(),
            'taskId' => $task->getId(),
            'addedAfterStart' => true,
            'expectedStatus' => 'not_planned',
            'status' => 'todo',
        ], $body);

        $this->entityManager()->clear();
        $reloadedSprint = $this->entityManager()->find(Sprint::class, $sprint->getId());
        self::assertNotNull($reloadedSprint);
        $notPlanned = $this->occurrences()->findNotPlanned($reloadedSprint);
        self::assertCount(1, $notPlanned);
        self::assertSame($task->getId(), $notPlanned[0]->getTask()->getId());
        $reloaded = $this->reloadTask($task);
        self::assertSame(TaskStatus::ToDo, $reloaded->getStatus());
        self::assertSame(3, $reloaded->getBacklogPosition());
    }

    public function testKeepsTheStatusOfATaskThatAlreadyTookPartInASprint(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam(false, 0);
        $closed = $this->persistSprint($team, true);
        $task = $this->persistTask($team, $type, 0, 2.0, TaskStatus::InProgress);
        $em = $this->entityManager();
        $em->persist(SprintOccurrence::planned($closed, $this->reloadTask($task), 2.0));
        $em->flush();
        $this->persistSprint($team, false, 2);

        $body = $this->add($team->getId(), ['taskId' => $task->getId()]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('in_progress', $body['status']);
    }

    public function testRefusedAdditions(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam(true, 0);
        $sprint = $this->persistSprint($team, false);

        $withoutStoryPoints = $this->persistTask($team, $type, 0, null);
        $body = $this->add($team->getId(), ['taskId' => $withoutStoryPoints->getId()]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('missing_required_story_points', $body['violation']);
        self::assertIsString($body['error']);

        $blocked = $this->persistTask($team, $type, 1, 2.0);
        $em = $this->entityManager();
        $alice = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($alice);
        $em->persist($this->reloadTask($blocked)->block($alice, 'Waiting'));
        $em->flush();
        $body = $this->add($team->getId(), ['taskId' => $blocked->getId()]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('blocked', $body['violation']);

        $inSprint = $this->persistTask($team, $type, 2, 2.0);
        $em = $this->entityManager();
        $managedSprint = $em->find(Sprint::class, $sprint->getId());
        self::assertNotNull($managedSprint);
        $em->persist(SprintOccurrence::planned($managedSprint, $this->reloadTask($inSprint), 2.0));
        $em->flush();
        $body = $this->add($team->getId(), ['taskId' => $inSprint->getId()]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('already_in_sprint', $body['violation']);

        [$strictTeam, $strictType] = $this->newTeam(false, 1);
        $this->persistSprint($strictTeam, false);
        $notApproved = $this->persistTask($strictTeam, $strictType, 0, 2.0);
        $body = $this->add($strictTeam->getId(), ['taskId' => $notApproved->getId()]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('not_ready_for_work', $body['violation']);

        $this->entityManager()->clear();
        $reloadedSprint = $this->entityManager()->find(Sprint::class, $sprint->getId());
        self::assertNotNull($reloadedSprint);
        self::assertSame([], $this->occurrences()->findNotPlanned($reloadedSprint));
    }

    public function testTeamTaskAndBodyErrors(): void
    {
        $this->loginAs('alice@example.com');
        [$team, $type] = $this->newTeam(false, 0);
        $task = $this->persistTask($team, $type, 0, 2.0);

        $body = $this->add(999999999, ['taskId' => $task->getId()]);
        self::assertResponseStatusCodeSame(404);
        self::assertIsString($body['error']);

        $body = $this->add($team->getId(), ['taskId' => $task->getId()]);
        self::assertResponseStatusCodeSame(409);
        self::assertIsString($body['error']);
        // TASK 188: machine code translated by the frontend.
        self::assertSame('no_active_sprint', $body['code'] ?? null);

        $this->persistSprint($team, false);
        [$otherTeam, $otherType] = $this->newTeam(false, 0);
        $foreign = $this->persistTask($otherTeam, $otherType, 0, 2.0);
        $body = $this->add($team->getId(), ['taskId' => $foreign->getId()]);
        self::assertResponseStatusCodeSame(422);
        self::assertIsString($body['error']);
        self::assertArrayNotHasKey('violation', $body);
        self::assertSame('task_not_in_backlog', $body['code'] ?? null);

        $done = $this->persistTask($team, $type, 1, 2.0, TaskStatus::Done);
        $this->add($team->getId(), ['taskId' => $done->getId()]);
        self::assertResponseStatusCodeSame(422);

        $this->add($team->getId(), []);
        self::assertResponseStatusCodeSame(422);
        $this->add($team->getId(), ['taskId' => 'abc']);
        self::assertResponseStatusCodeSame(422);

        $this->entityManager()->clear();
        self::assertFalse($this->occurrences()->hasParticipatedInASprint($this->reloadTask($task)));
        self::assertFalse($this->occurrences()->hasParticipatedInASprint($this->reloadTask($done)));
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>
     */
    private function add(?int $teamId, array $payload): array
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$teamId.'/active-sprint/tasks', $payload);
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
    private function newTeam(bool $storyPointsRequired, int $requiredApprovals): array
    {
        $em = $this->entityManager();
        $team = new Team('Add team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Add type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $association->changeStoryPointsRequired($storyPointsRequired);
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

    private function persistTask(Team $team, TaskType $type, int $position, ?float $storyPoints, TaskStatus $status = TaskStatus::ToDo): Task
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        $type = $em->find(TaskType::class, $type->getId());
        $creator = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        self::assertNotNull($creator);
        $project = new Project('Add project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task('Add task '.$position, $project, $team, $type, $creator);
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
