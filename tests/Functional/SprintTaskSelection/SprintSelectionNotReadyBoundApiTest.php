<?php

namespace App\Tests\Functional\SprintTaskSelection;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 121: POST /api/teams/{id}/sprint-selection {"boundTaskId"} refuses a bound that is not
 * Ready for work instead of ignoring it silently.
 *
 * - Bound not Ready for work: 422 {"error"}, an explicit message naming the task and saying it is
 *   not Ready for work (InvalidSprintSelectionBoundException).
 * - Bound Done or archived: 422 {"error"} (not in the backlog).
 * - Bound Ready for work: unchanged, the ready tasks from the top down to the bound, the first
 *   task not Ready for work above it stopping the selection.
 */
final class SprintSelectionNotReadyBoundApiTest extends WebTestCase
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
        $this->register('bob@example.com', 'Bob');
    }

    public function testABoundNotReadyForWorkIsRefusedWithAnExplicitMessage(): void
    {
        [$team, $tasks] = $this->auditBacklog();
        $this->loginAs('bob@example.com');

        $body = $this->select($team->getId(), ['boundTaskId' => $tasks[3]->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $body);
        self::assertIsString($body['error']);
        self::assertStringContainsString((string) $tasks[3]->getId(), $body['error']);
        self::assertMatchesRegularExpression('/not Ready for work/i', $body['error']);
        self::assertArrayNotHasKey('items', $body);
    }

    public function testANotReadyFirstTaskAsBoundIsRefused(): void
    {
        [$team, $ready, $notReady] = $this->newTeam();
        $first = $this->persistTask($team, $notReady, 0);
        $this->persistTask($team, $ready, 1);
        $this->loginAs('bob@example.com');

        $body = $this->select($team->getId(), ['boundTaskId' => $first->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertIsString($body['error'] ?? null);
        self::assertMatchesRegularExpression('/not Ready for work/i', $body['error']);
    }

    public function testABlockedBoundIsRefusedAsNotReady(): void
    {
        [$team, $ready] = $this->newTeam();
        $this->persistTask($team, $ready, 0);
        $blocked = $this->persistTask($team, $ready, 1);
        $blocked->block($this->entityManager()->find(Developer::class, $this->alice->getId()), 'Waiting for the API');
        $this->entityManager()->flush();
        $this->loginAs('bob@example.com');

        $body = $this->select($team->getId(), ['boundTaskId' => $blocked->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertIsString($body['error'] ?? null);
        self::assertMatchesRegularExpression('/not Ready for work/i', $body['error']);
    }

    public function testADoneBoundIsRefused(): void
    {
        [$team, $ready] = $this->newTeam();
        $this->persistTask($team, $ready, 0);
        $done = $this->persistTask($team, $ready, 1, TaskStatus::Done);
        $this->loginAs('bob@example.com');

        $body = $this->select($team->getId(), ['boundTaskId' => $done->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertIsString($body['error'] ?? null);
        self::assertNotSame('', $body['error']);
        self::assertArrayNotHasKey('items', $body);
    }

    public function testAnArchivedBoundIsRefused(): void
    {
        [$team, $ready] = $this->newTeam();
        $this->persistTask($team, $ready, 0);
        $archived = $this->persistTask($team, $ready, 1);
        $archived->archive($this->entityManager()->find(Developer::class, $this->alice->getId()), 'Obsolete');
        $this->entityManager()->flush();
        $this->loginAs('bob@example.com');

        $body = $this->select($team->getId(), ['boundTaskId' => $archived->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertIsString($body['error'] ?? null);
        self::assertNotSame('', $body['error']);
        self::assertArrayNotHasKey('items', $body);
    }

    /** Non-regression: a Ready bound keeps the TASK 045 rule. */
    public function testAReadyBoundKeepsTheSelectionRule(): void
    {
        [$team, $tasks] = $this->auditBacklog();
        $this->loginAs('bob@example.com');

        $body = $this->select($team->getId(), ['boundTaskId' => $tasks[1]->getId()]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$tasks[0]->getId(), $tasks[1]->getId()], $this->ids($body));

        $body = $this->select($team->getId(), ['boundTaskId' => $tasks[2]->getId()]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$tasks[0]->getId(), $tasks[1]->getId(), $tasks[2]->getId()], $this->ids($body));

        // The ready bound below the not-ready task 4: the selection stops before task 4.
        $body = $this->select($team->getId(), ['boundTaskId' => $tasks[4]->getId()]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$tasks[0]->getId(), $tasks[1]->getId(), $tasks[2]->getId()], $this->ids($body));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * The backlog of the audit: 1R 2R 3R 4N 5R.
     *
     * @return array{Team, list<Task>}
     */
    private function auditBacklog(): array
    {
        [$team, $ready, $notReady] = $this->newTeam();
        $tasks = [];
        foreach ([true, true, true, false, true] as $position => $isReady) {
            $tasks[] = $this->persistTask($team, $isReady ? $ready : $notReady, $position);
        }

        return [$team, $tasks];
    }

    /**
     * @param array<mixed> $body
     *
     * @return list<int>
     */
    private function ids(array $body): array
    {
        self::assertIsArray($body['items'] ?? null);

        return array_values(array_map(static fn (array $item): int => $item['id'], $body['items']));
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>
     */
    private function select(int $teamId, array $payload): array
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$teamId.'/sprint-selection', $payload);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    /**
     * A team with a type always Ready for work and a type never ready (one approval required).
     *
     * @return array{Team, TaskType, TaskType}
     */
    private function newTeam(): array
    {
        $team = new Team('Ready bound team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $this->entityManager()->persist($team);

        return [$team, $this->newType($team, 0), $this->newType($team, 1)];
    }

    private function newType(Team $team, int $requiredApprovals): TaskType
    {
        $em = $this->entityManager();
        $type = new TaskType('Ready bound type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return $type;
    }

    private function persistTask(Team $team, TaskType $type, int $position, TaskStatus $status = TaskStatus::ToDo): Task
    {
        $em = $this->entityManager();
        $project = new Project('Ready bound project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $creator = $em->find(Developer::class, $this->alice->getId());
        $task = new Task('Ready bound task '.$position, $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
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
