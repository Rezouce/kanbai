<?php

namespace App\Tests\Functional\SprintStart;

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
 * TASK 164 (Kanbai.md TASK 045 and 049): at the real start, POST /api/teams/{id}/sprints checks
 * again, under the locks of the start, that the submitted tasks are still the selection of
 * App\Domain\Sprint\SprintSelectionBound in the current backlog: the tasks from the top of the
 * team backlog down to the last submitted one, none skipped. Otherwise (a task skipped, Ready or
 * not, e.g. after a concurrent reordering): 409 {"error", "code": "sprint_selection_changed"}
 * (TASK 186: the code lets the frontend go back to the selection), nothing is written.
 */
final class SprintStartSelectionBoundApiTest extends WebTestCase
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

    public function testAStartSkippingATaskNotReadyIsRefused(): void
    {
        [$team, $type] = $this->newTeam();
        $first = $this->persistTask($team, $type, 0);
        $blocked = $this->persistTask($team, $type, 1);
        $third = $this->persistTask($team, $type, 2);
        $this->block($blocked);
        $this->loginAs('alice@example.com');

        $body = $this->start($team, [$first, $third]);

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $body);
        self::assertSame('sprint_selection_changed', $body['code'] ?? null);
        self::assertStringContainsString('backlog', $body['error']);
        self::assertSame(0, $this->countSprints($team));
    }

    public function testAStartSkippingAReadyTaskIsRefused(): void
    {
        [$team, $type] = $this->newTeam();
        $this->persistTask($team, $type, 0);
        $second = $this->persistTask($team, $type, 1);
        $this->loginAs('alice@example.com');

        $body = $this->start($team, [$second]);

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $body);
        self::assertSame('sprint_selection_changed', $body['code'] ?? null);
        self::assertSame(0, $this->countSprints($team));
    }

    public function testABacklogReorderedSinceTheSelectionRefusesTheStart(): void
    {
        [$team, $type] = $this->newTeam();
        $first = $this->persistTask($team, $type, 0);
        $second = $this->persistTask($team, $type, 1);
        $third = $this->persistTask($team, $type, 2);
        $this->loginAs('alice@example.com');

        // Selection by the bound on the second task: the first two.
        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/sprint-selection', ['boundTaskId' => $second->getId()]);
        self::assertResponseStatusCodeSame(200);

        // A concurrent reordering moves the third task to the top.
        $em = $this->entityManager();
        $em->find(Task::class, $third->getId())?->setBacklogPosition(-1);
        $em->flush();

        $body = $this->start($team, [$first, $second]);

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $body);
        self::assertSame('sprint_selection_changed', $body['code'] ?? null);
        self::assertSame(0, $this->countSprints($team));
    }

    public function testAValidPrefixStillStarts(): void
    {
        [$team, $type] = $this->newTeam();
        $first = $this->persistTask($team, $type, 0);
        $second = $this->persistTask($team, $type, 1);
        $blocked = $this->persistTask($team, $type, 2);
        $this->persistTask($team, $type, 3);
        $this->block($blocked);
        $this->loginAs('alice@example.com');

        $body = $this->start($team, [$second, $first]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame([$first->getId(), $second->getId()], $body['taskIds']);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param list<Task> $tasks
     *
     * @return array<mixed>
     */
    private function start(Team $team, array $tasks): array
    {
        $this->client->jsonRequest('POST', '/api/teams/'.$team->getId().'/sprints', [
            'tasks' => array_map(static fn (Task $task): array => ['taskId' => $task->getId(), 'storyPoints' => 3], $tasks),
        ]);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function countSprints(Team $team): int
    {
        return $this->entityManager()->getRepository(Sprint::class)->count(['team' => $team->getId()]);
    }

    /**
     * @return array{Team, TaskType}
     */
    private function newTeam(): array
    {
        $em = $this->entityManager();
        $team = new Team('Bound team '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $type = new TaskType('Bound type '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals(0);
        $association->changeStoryPointsRequired(false);
        $em->persist($team);
        $em->persist($type);
        $em->persist($association);
        $em->flush();

        return [$team, $type];
    }

    private function persistTask(Team $team, TaskType $type, int $position): Task
    {
        $em = $this->entityManager();
        $team = $em->find(Team::class, $team->getId());
        $type = $em->find(TaskType::class, $type->getId());
        $creator = $em->find(Developer::class, $this->alice->getId());
        self::assertNotNull($team);
        self::assertNotNull($type);
        self::assertNotNull($creator);
        $project = new Project('Bound project '.$this->suffix.' '.bin2hex(random_bytes(3)));
        $task = new Task('Bound task '.$position, $project, $team, $type, $creator);
        $task->setBacklogPosition($position);
        $task->setStoryPoints(3.0);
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
