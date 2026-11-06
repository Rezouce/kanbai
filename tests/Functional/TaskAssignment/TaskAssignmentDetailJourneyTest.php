<?php

namespace App\Tests\Functional\TaskAssignment;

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
 * TASK 089: the assignment journeys of the task detail page, through the requests the SPA sends.
 *
 * The page reads GET /api/tasks/{id} ("assignees" and "actions.assign"), offers "M'assigner"
 * (POST /api/tasks/{id}/assignees/me) and a remove button per assignee
 * (DELETE /api/tasks/{id}/assignees/{developerId}), then shows the "assignees" of the response.
 * - Several developers can be assigned and are all listed, in assignment order.
 * - Any active developer assigns himself and removes any assignee, deactivated ones included.
 * - A deactivated assignee stays listed (name, avatar) but is not offered for a new assignment
 *   (absent from GET /api/developers/assignable).
 * - A blocked task: "actions.assign" is false and the changes are refused with an explicit
 *   409 {"error"} naming the blocking, nothing changes.
 */
final class TaskAssignmentDetailJourneyTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testSeveralDevelopersAssignThemselvesAndRemoveEachOtherFromTheDetail(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice);

        $this->loginAs('bob@example.com');
        $detail = $this->detail($task);
        self::assertTrue($detail['actions']['assign']);
        self::assertSame([], $detail['assignees']);
        self::assertSame([$bob->getId()], array_column($this->post($task), 'id'));

        $this->loginAs('carol@example.com');
        self::assertSame([$bob->getId(), $carol->getId()], array_column($this->post($task), 'id'));
        self::assertSame(['Bob', 'Carol'], array_column($this->detail($task)['assignees'], 'name'));

        // Carol removes Bob, then herself.
        self::assertSame([$carol->getId()], array_column($this->delete($task, $bob), 'id'));
        self::assertSame([], $this->delete($task, $carol));
        self::assertSame([], $this->detail($task)['assignees']);
    }

    public function testADeactivatedAssigneeStaysInTheDetailCanBeRemovedAndIsNotOfferedAnymore(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $dave = $this->register('dave@example.com', 'Dave', 'avatars/dave.png');
        $task = $this->persistTask($alice, assignees: [$dave]);
        $this->deactivate($dave);

        $this->loginAs('bob@example.com');
        $assignees = $this->detail($task)['assignees'];
        self::assertSame([$dave->getId()], array_column($assignees, 'id'));
        self::assertSame('Dave', $assignees[0]['name']);
        self::assertIsString($assignees[0]['avatar']);
        self::assertStringStartsWith('/api/developers/'.$dave->getId().'/avatar', $assignees[0]['avatar']);

        $this->client->request('GET', '/api/developers/assignable');
        self::assertResponseStatusCodeSame(200);
        $offered = array_column($this->json(), 'id');
        self::assertContains($bob->getId(), $offered);
        self::assertNotContains($dave->getId(), $offered);

        // Bob assigns himself next to Dave, then removes Dave.
        self::assertSame([$dave->getId(), $bob->getId()], array_column($this->post($task), 'id'));
        self::assertSame([$bob->getId()], array_column($this->delete($task, $dave), 'id'));
    }

    public function testABlockedTaskOffersNoAssignmentChangeAndRefusesItExplicitly(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, assignees: [$carol], blocked: true);

        $this->loginAs('bob@example.com');
        $detail = $this->detail($task);
        self::assertFalse($detail['actions']['assign']);
        self::assertSame([$carol->getId()], array_column($detail['assignees'], 'id'));

        foreach ([
            ['POST', '/api/tasks/'.$task->getId().'/assignees/me'],
            ['DELETE', '/api/tasks/'.$task->getId().'/assignees/'.$carol->getId()],
        ] as [$method, $url]) {
            $this->client->request($method, $url);
            self::assertResponseStatusCodeSame(409);
            $error = $this->json()['error'] ?? null;
            self::assertIsString($error);
            self::assertStringContainsString('blocked', $error);
        }

        self::assertSame([$carol->getId()], array_column($this->detail($task)['assignees'], 'id'));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<string, mixed>
     */
    private function detail(Task $task): array
    {
        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);

        return $this->json();
    }

    /**
     * @return list<array<string, mixed>> the assignees of the response
     */
    private function post(Task $task): array
    {
        $this->client->request('POST', '/api/tasks/'.$task->getId().'/assignees/me');
        self::assertResponseStatusCodeSame(200);

        return $this->json()['assignees'];
    }

    /**
     * @return list<array<string, mixed>> the assignees of the response
     */
    private function delete(Task $task, Developer $assignee): array
    {
        $this->client->request('DELETE', '/api/tasks/'.$task->getId().'/assignees/'.$assignee->getId());
        self::assertResponseStatusCodeSame(200);

        return $this->json()['assignees'];
    }

    /**
     * @param list<Developer> $assignees
     */
    private function persistTask(Developer $creator, array $assignees = [], bool $blocked = false): Task
    {
        $em = $this->entityManager();
        $team = new Team('Core '.$this->suffix);
        $type = new TaskType('Feature '.$this->suffix);
        $project = new Project('Assignments '.$this->suffix);
        $task = new Task('Assign me', $project, $team, $type, $this->managed($creator));
        foreach ($assignees as $assignee) {
            $task->assign($this->managed($assignee));
        }
        foreach ([$team, $type, $project, new TeamTaskType($team, $type), $task] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        if ($blocked) {
            $task->block($this->managed($creator), 'Waiting for the API');
            $em->flush();
        }

        return $task;
    }

    private function register(string $email, string $name, ?string $avatar = null): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, self::PASSWORD, $avatar);
    }

    private function deactivate(Developer $developer): void
    {
        $this->managed($developer)->deactivate();
        $this->entityManager()->flush();
    }

    private function loginAs(string $email): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
    }

    private function managed(Developer $developer): Developer
    {
        if ($this->entityManager()->contains($developer)) {
            return $developer;
        }
        $managed = $this->entityManager()->find(Developer::class, $developer->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return array<mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
