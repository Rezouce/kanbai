<?php

namespace App\Tests\Functional\TaskAssignment;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use App\Tests\Functional\TaskViewComparisonTrait;
use App\Tests\Functional\VersionedAvatarUrlTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 033: task assignments through the API.
 *
 * - POST /api/tasks/{id}/assignees/me (authenticated) -> 200 with the task JSON (same shape as
 *   GET /api/tasks/{id}): the logged-in developer adds HIMSELF, appended at the end of the
 *   assignee order; idempotent (already assigned -> 200, no duplicate, order unchanged).
 * - DELETE /api/tasks/{id}/assignees/{developerId} (authenticated) -> 200 with the task JSON: any
 *   developer removes any assignee (himself, another one, a deactivated one); not assigned -> 200
 *   (no-op); unknown developer -> 404.
 * - There is no way to assign someone else: no mutating route on /api/tasks/{id}/assignees/{developerId}
 *   other than DELETE, nor on /api/tasks/{id}/assignees (404 or 405, nothing changes).
 * - "assignees" in the task JSON: [{"id", "name", "avatar"}] in assignment order; deactivated
 *   assignees stay listed with their name and avatar URL; they are not offered by
 *   GET /api/developers/assignable.
 * - Assigning changes neither the approvals ("approvalCount", "readyForWork") nor the status;
 *   allowed for backlog tasks and tasks in an active sprint.
 * - Anonymous -> 401; unknown task -> 404 {"error"}; nothing changes.
 */
final class TaskAssignmentApiTest extends WebTestCase
{
    use TaskViewComparisonTrait;
    use VersionedAvatarUrlTrait;

    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---------------------------------------------------------------- self-assignment

    public function testADeveloperAssignsHimself(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob', 'avatars/bob.png');
        $task = $this->persistTask($alice);
        $this->loginAs('bob@example.com');

        $json = $this->assignMe($task);

        self::assertSame([
            ['id' => $bob->getId(), 'name' => 'Bob', 'avatar' => self::assertVersionedAvatarUrl($bob->getId(), $json['assignees'][0]['avatar'] ?? null)],
        ], $json['assignees']);
        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
        self::assertTaskViewSameAsDetail($json, $this->show($task));
    }

    public function testSeveralDevelopersAreListedInAssignmentOrder(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice);

        $this->loginAs('carol@example.com');
        $this->assignMe($task);
        $this->loginAs('alice@example.com');
        $this->assignMe($task);
        $this->loginAs('bob@example.com');
        $json = $this->assignMe($task);

        $expected = [$carol->getId(), $alice->getId(), $bob->getId()];
        self::assertSame($expected, array_column($json['assignees'], 'id'));
        self::assertSame(['Carol', 'Alice', 'Bob'], array_column($json['assignees'], 'name'));
        self::assertSame($expected, $this->storedAssigneeIds($task));
        self::assertSame($expected, array_column($this->show($task)['assignees'], 'id'));
    }

    public function testAssigningHimselfAgainIsIdempotent(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice);
        $this->loginAs('bob@example.com');
        $this->assignMe($task);
        $this->loginAs('alice@example.com');
        $this->assignMe($task);
        $this->loginAs('bob@example.com');

        $json = $this->assignMe($task);

        self::assertSame([$bob->getId(), $alice->getId()], array_column($json['assignees'], 'id'));
        self::assertSame([$bob->getId(), $alice->getId()], $this->storedAssigneeIds($task));
    }

    // ---------------------------------------------------------------- removal

    public function testADeveloperRemovesAnotherAssignee(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, assignees: [$bob, $carol]);
        $this->loginAs('alice@example.com');

        $json = $this->unassign($task, $bob->getId());

        self::assertSame([['id' => $carol->getId(), 'name' => 'Carol', 'avatar' => null]], $json['assignees']);
        self::assertSame([$carol->getId()], $this->storedAssigneeIds($task));
        self::assertTaskViewSameAsDetail($json, $this->show($task));
    }

    public function testADeveloperRemovesHimself(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, assignees: [$bob]);
        $this->loginAs('bob@example.com');

        $json = $this->unassign($task, $bob->getId());

        self::assertSame([], $json['assignees']);
        self::assertSame([], $this->storedAssigneeIds($task));
    }

    public function testRemovingADeveloperWhoIsNotAssignedIsANoOp(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, assignees: [$carol]);
        $this->loginAs('alice@example.com');

        $json = $this->unassign($task, $bob->getId());

        self::assertSame([$carol->getId()], array_column($json['assignees'], 'id'));
        self::assertSame([$carol->getId()], $this->storedAssigneeIds($task));
    }

    public function testRemovingAnUnknownDeveloperIsNotFound(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, assignees: [$bob]);
        $this->loginAs('alice@example.com');

        $this->client->request('DELETE', '/api/tasks/'.$task->getId().'/assignees/999999999');

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
    }

    public function testARemovedDeveloperWhoAssignsHimselfAgainComesLast(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, assignees: [$bob, $carol]);
        $this->loginAs('bob@example.com');

        $this->unassign($task, $bob->getId());
        $json = $this->assignMe($task);

        self::assertSame([$carol->getId(), $bob->getId()], array_column($json['assignees'], 'id'));
        self::assertSame([$carol->getId(), $bob->getId()], $this->storedAssigneeIds($task));
    }

    // ---------------------------------------------------------------- nobody assigns someone else

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function assignSomeoneElseAttempts(): iterable
    {
        yield 'POST /assignees/{developerId}' => ['POST', '/assignees/{bob}'];
        yield 'PUT /assignees/{developerId}' => ['PUT', '/assignees/{bob}'];
        yield 'PATCH /assignees/{developerId}' => ['PATCH', '/assignees/{bob}'];
        yield 'POST /assignees' => ['POST', '/assignees'];
        yield 'PUT /assignees' => ['PUT', '/assignees'];
        yield 'PATCH /assignees' => ['PATCH', '/assignees'];
    }

    #[DataProvider('assignSomeoneElseAttempts')]
    public function testADeveloperCannotAssignSomeoneElse(string $method, string $path): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest($method, '/api/tasks/'.$task->getId().str_replace('{bob}', (string) $bob->getId(), $path), [
            'developerId' => $bob->getId(),
            'assignees' => [$bob->getId()],
        ]);

        self::assertContains($this->client->getResponse()->getStatusCode(), [404, 405]);
        self::assertSame([], $this->storedAssigneeIds($task));
    }

    // ---------------------------------------------------------------- deactivated developers

    public function testADeactivatedAssigneeStaysListedWithNameAndAvatar(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol', 'avatars/carol.png');
        $task = $this->persistTask($alice, assignees: [$carol, $bob]);
        $this->loginAs('alice@example.com');

        $this->client->request('POST', '/api/developers/'.$carol->getId().'/deactivate');
        self::assertResponseStatusCodeSame(200);

        $assignees = $this->show($task)['assignees'];
        self::assertSame([
            ['id' => $carol->getId(), 'name' => 'Carol', 'avatar' => self::assertVersionedAvatarUrl($carol->getId(), $assignees[0]['avatar'] ?? null)],
            ['id' => $bob->getId(), 'name' => 'Bob', 'avatar' => null],
        ], $assignees);
        self::assertSame([$carol->getId(), $bob->getId()], $this->storedAssigneeIds($task));

        // Still shown after another developer assigns himself.
        $json = $this->assignMe($task);
        self::assertSame([$carol->getId(), $bob->getId(), $alice->getId()], array_column($json['assignees'], 'id'));
        self::assertSame('Carol', $json['assignees'][0]['name']);
    }

    public function testADeactivatedAssigneeCanBeRemoved(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, assignees: [$carol, $bob]);
        $this->deactivate($carol);
        $this->loginAs('bob@example.com');

        $json = $this->unassign($task, $carol->getId());

        self::assertSame([$bob->getId()], array_column($json['assignees'], 'id'));
        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
    }

    public function testADeactivatedAssigneeIsNotOfferedForNewAssignments(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $carol = $this->register('carol@example.com', 'Carol');
        $this->persistTask($alice, assignees: [$carol]);
        $this->deactivate($carol);
        $this->loginAs('alice@example.com');

        $this->client->request('GET', '/api/developers/assignable');

        self::assertResponseStatusCodeSame(200);
        $ids = array_column($this->responseJson(), 'id');
        self::assertContains($alice->getId(), $ids);
        self::assertNotContains($carol->getId(), $ids);
    }

    // ---------------------------------------------------------------- independence from approvals and status

    public function testAssignmentsChangeNeitherTheApprovalsNorTheStatus(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, requiredApprovals: 1, approvers: [$bob]);
        $this->loginAs('bob@example.com');
        $before = $this->show($task);
        self::assertSame(1, $before['approvalCount']);
        self::assertTrue($before['readyForWork']);

        $assigned = $this->assignMe($task);
        $removed = $this->unassign($task, $bob->getId());

        foreach ([$assigned, $removed] as $json) {
            self::assertSame(1, $json['approvalCount']);
            self::assertTrue($json['readyForWork']);
            self::assertSame('todo', $json['status']);
        }
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM approval WHERE task_id = ?', [$task->getId()]));
        self::assertSame('todo', $this->connection()->fetchOne('SELECT status FROM task WHERE id = ?', [$task->getId()]));
    }

    public function testATaskInAnActiveSprintCanBeAssigned(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, inActiveSprint: true);
        $this->loginAs('bob@example.com');

        $json = $this->assignMe($task);
        self::assertSame([$bob->getId()], array_column($json['assignees'], 'id'));

        $json = $this->unassign($task, $bob->getId());
        self::assertSame([], $json['assignees']);
        self::assertSame([], $this->storedAssigneeIds($task));
    }

    // ---------------------------------------------------------------- errors

    public function testAnonymousCannotAssignHimself(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice);

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/assignees/me');

        self::assertResponseStatusCodeSame(401);
        self::assertSame([], $this->storedAssigneeIds($task));
    }

    public function testAnonymousCannotRemoveAnAssignee(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, assignees: [$bob]);

        $this->client->request('DELETE', '/api/tasks/'.$task->getId().'/assignees/'.$bob->getId());

        self::assertResponseStatusCodeSame(401);
        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
    }

    public function testAssigningHimselfToAnUnknownTaskIsNotFound(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->loginAs('alice@example.com');

        $this->client->request('POST', '/api/tasks/999999999/assignees/me');

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM task_assignment WHERE developer_id = ?', [$alice->getId()]));
    }

    public function testRemovingFromAnUnknownTaskIsNotFound(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->loginAs('alice@example.com');

        $this->client->request('DELETE', '/api/tasks/999999999/assignees/'.$alice->getId());

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<string, mixed>
     */
    private function assignMe(Task $task): array
    {
        $this->client->request('POST', '/api/tasks/'.$task->getId().'/assignees/me');
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    /**
     * @return array<string, mixed>
     */
    private function unassign(Task $task, ?int $developerId): array
    {
        $this->client->request('DELETE', '/api/tasks/'.$task->getId().'/assignees/'.$developerId);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return $this->responseJson();
    }

    /**
     * @return array<string, mixed>
     */
    private function show(Task $task): array
    {
        $this->client->request('GET', '/api/tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(200);

        return $this->responseJson();
    }

    /**
     * A backlog task of $creator in a new team, type (associated) and project, with the given
     * assignees (in that order) and approvers set up directly.
     *
     * @param list<Developer> $assignees
     * @param list<Developer> $approvers
     */
    private function persistTask(Developer $creator, array $assignees = [], int $requiredApprovals = 0, array $approvers = [], bool $inActiveSprint = false): Task
    {
        $em = $this->entityManager();
        $team = new Team('Core '.$this->suffix);
        $type = new TaskType('Feature '.$this->suffix);
        $project = new Project('Assignments '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $task = new Task('Assign me', $project, $team, $type, $this->managed($creator));
        foreach ($assignees as $assignee) {
            $task->assign($this->managed($assignee));
        }
        foreach ($approvers as $approver) {
            $task->approve($this->managed($approver));
        }
        foreach ([$team, $type, $project, $association, $task] as $entity) {
            $em->persist($entity);
        }
        if ($inActiveSprint) {
            $sprint = new Sprint($team, 1, 'Sprint 1');
            $em->persist($sprint);
            $em->persist(SprintOccurrence::planned($sprint, $task, null));
        }
        $em->flush();

        return $task;
    }

    /**
     * @return list<int>
     */
    private function storedAssigneeIds(Task $task): array
    {
        return array_map('intval', $this->connection()->fetchFirstColumn(
            'SELECT developer_id FROM task_assignment WHERE task_id = ? ORDER BY assigned_at, id',
            [$task->getId()],
        ));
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

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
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
