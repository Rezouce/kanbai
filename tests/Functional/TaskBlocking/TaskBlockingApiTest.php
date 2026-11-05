<?php

namespace App\Tests\Functional\TaskBlocking;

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
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use App\Tests\Functional\TaskViewComparisonTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 041: blocking a task through the API.
 *
 * - POST /api/tasks/{id}/block (authenticated) with {"comment": "..."} -> 200 with the task JSON
 *   (same shape as GET /api/tasks/{id}): "blocked" true, "readyForWork" false, "status" unchanged.
 *   The blockage is recorded in the task history (table blockage: comment, blocked_by = the
 *   logged-in developer, blocked_at = now, active). The comment is NOT in the task JSON.
 * - Allowed only for a task in an active sprint (a sprint not closed) whose status is To do or
 *   In progress. Otherwise nothing is recorded:
 *     - Done -> 409 {"error"}
 *     - not in an active sprint (never in a sprint, or only in closed sprints) -> 409 {"error"}
 *     - already blocked -> 409 {"error"}; the current blockage is untouched
 * - Missing, null or blank comment -> 422, nothing recorded.
 * - Every block event is kept: closed cycles are never altered, a new cycle is appended.
 * - Only POST is routed on /api/tasks/{id}/block (405 otherwise).
 * - Anonymous -> 401; unknown task -> 404 {"error"}; nothing changes.
 */
final class TaskBlockingApiTest extends WebTestCase
{
    use TaskViewComparisonTrait;

    private const string PASSWORD = 'S3cret-password!';
    private const string COMMENT = 'Waiting for the API key from the vendor';
    private const array TASK_VIEW_KEYS = [
        'id', 'title', 'description', 'dod', 'project', 'team', 'type', 'storyPoints', 'status',
        'backlogPosition', 'blocked', 'readyForWork', 'approvalCount', 'requiredApprovals',
        'creator', 'assignees', 'createdAt', 'updatedAt',
    ];

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---------------------------------------------------------------- success

    /**
     * @return iterable<string, array{TaskStatus}>
     */
    public static function blockableStatuses(): iterable
    {
        yield 'To do' => [TaskStatus::ToDo];
        yield 'In progress' => [TaskStatus::InProgress];
    }

    #[DataProvider('blockableStatuses')]
    public function testATaskOfAnActiveSprintIsBlockedWithItsComment(TaskStatus $status): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, status: $status, sprint: 'active');
        $this->loginAs('bob@example.com');
        $before = microtime(true);

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/block', ['comment' => self::COMMENT]);

        $after = microtime(true);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->responseJson();
        self::assertSame($task->getId(), $json['id']);
        self::assertTrue($json['blocked']);
        self::assertFalse($json['readyForWork']);
        self::assertSame($status->value, $json['status'], 'Blocking never changes the status.');
        self::assertTaskViewSameAsDetail($json, $this->show($task));

        $rows = $this->blockageRows($task);
        self::assertCount(1, $rows);
        self::assertSame(self::COMMENT, $rows[0]['comment']);
        self::assertSame((int) $bob->getId(), (int) $rows[0]['blocked_by_id']);
        self::assertNull($rows[0]['unblocked_at']);
        self::assertNull($rows[0]['unblocked_by_id']);
        self::assertGreaterThanOrEqual($before - 1, (float) $rows[0]['blocked_epoch']);
        self::assertLessThanOrEqual($after + 1, (float) $rows[0]['blocked_epoch']);
    }

    public function testBlockingKeepsTheStatusOfTheTaskUntouched(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, status: TaskStatus::InProgress, sprint: 'active');
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/block', ['comment' => self::COMMENT]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('in_progress', $this->responseJson()['status']);
        self::assertSame('in_progress', $this->statusOf($task));
    }

    // ---------------------------------------------------------------- refusals (nothing recorded)

    public function testADoneTaskCannotBeBlocked(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, status: TaskStatus::Done, sprint: 'active');
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/block', ['comment' => self::COMMENT]);

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([], $this->blockageRows($task));
        self::assertSame('done', $this->statusOf($task));
        self::assertFalse($this->show($task)['blocked']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sprintsWithoutAnActiveOne(): iterable
    {
        yield 'never in a sprint' => ['none'];
        yield 'only in a closed sprint' => ['closed'];
    }

    #[DataProvider('sprintsWithoutAnActiveOne')]
    public function testATaskOutsideAnActiveSprintCannotBeBlocked(string $sprint): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, status: TaskStatus::ToDo, sprint: $sprint);
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/block', ['comment' => self::COMMENT]);

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([], $this->blockageRows($task));
        self::assertFalse($this->show($task)['blocked']);
    }

    public function testAnAlreadyBlockedTaskIsRefusedAndTheCurrentBlockageIsUntouched(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, status: TaskStatus::InProgress, sprint: 'active', blockedBy: $alice);
        $original = $this->blockageRows($task);
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/block', ['comment' => 'Another reason']);

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame($original, $this->blockageRows($task));
        self::assertTrue($this->show($task)['blocked']);
        self::assertSame((int) $alice->getId(), (int) $this->blockageRows($task)[0]['blocked_by_id']);
        self::assertNotSame((int) $bob->getId(), (int) $this->blockageRows($task)[0]['blocked_by_id']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function missingComments(): iterable
    {
        yield 'missing' => [[]];
        yield 'null' => [['comment' => null]];
        yield 'empty' => [['comment' => '']];
        yield 'spaces' => [['comment' => '   ']];
        yield 'whitespace characters' => [['comment' => " \n\t\r "]];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('missingComments')]
    public function testTheBlockingCommentIsMandatory(array $body): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, status: TaskStatus::ToDo, sprint: 'active');
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/block', $body);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->blockageRows($task));
        self::assertFalse($this->show($task)['blocked']);
    }

    // ---------------------------------------------------------------- history

    public function testEveryBlockEventIsKeptAndANewCycleIsAppended(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, status: TaskStatus::ToDo, sprint: 'active');
        $this->insertClosedBlockage($task, $alice, $bob, 'Waiting for design', '2026-10-01 09:00:00+00', '2026-10-02 10:00:00+00');
        $this->insertClosedBlockage($task, $bob, $alice, 'Production incident', '2026-10-05 08:00:00+00', '2026-10-05 17:30:00+00');
        $history = $this->blockageRows($task);
        $this->loginAs('carol@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/block', ['comment' => self::COMMENT]);

        self::assertResponseStatusCodeSame(200);
        $rows = $this->blockageRows($task);
        self::assertCount(3, $rows);
        foreach ($history as $index => $closed) {
            self::assertSame($closed, $rows[$index], 'Closed blockage cycles are never altered.');
        }
        self::assertSame(self::COMMENT, $rows[2]['comment']);
        self::assertSame((int) $carol->getId(), (int) $rows[2]['blocked_by_id']);
        self::assertNull($rows[2]['unblocked_at']);
    }

    public function testTheCommentIsInTheHistoryAndTheBlockagesButNotInTheTaskView(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, status: TaskStatus::ToDo, sprint: 'active');
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/block', ['comment' => self::COMMENT]);
        self::assertResponseStatusCodeSame(200);
        self::assertStringNotContainsString(self::COMMENT, (string) $this->client->getResponse()->getContent());

        // The TaskView keys of GET /api/tasks/{id}: the comment is in none of their values.
        $detail = $this->show($task);
        foreach (self::TASK_VIEW_KEYS as $key) {
            self::assertArrayHasKey($key, $detail);
        }
        $taskView = array_intersect_key($detail, array_flip(self::TASK_VIEW_KEYS));
        self::assertStringNotContainsString(self::COMMENT, (string) json_encode($taskView));

        // The comment is in the blockages of the task detail (TASK 070) ...
        self::assertSame(self::COMMENT, $detail['blockages'][0]['comment'] ?? null);

        // ... and in the history.
        $this->client->request('GET', '/api/tasks/'.$task->getId().'/history');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::COMMENT, $this->responseJson()['blockages'][0]['comment'] ?? null);

        $rows = $this->blockageRows($task);
        self::assertSame(self::COMMENT, $rows[0]['comment']);
        self::assertGreaterThan(0, (float) $rows[0]['blocked_epoch']);
    }

    // ---------------------------------------------------------------- state exposed and readiness

    public function testTheBlockedStateIsExposedInTheTaskJson(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, status: TaskStatus::ToDo, sprint: 'active');
        $this->loginAs('bob@example.com');
        self::assertFalse($this->show($task)['blocked']);

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/block', ['comment' => self::COMMENT]);
        self::assertResponseStatusCodeSame(200);

        $json = $this->show($task);
        self::assertTrue($json['blocked']);
        self::assertSame('todo', $json['status']);
        self::assertSame($json, $this->responseJson());
    }

    public function testABlockedTaskIsNeverReadyForWork(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        // Required approvals reached: ready for work until blocked.
        $task = $this->persistTask($alice, status: TaskStatus::InProgress, sprint: 'active', requiredApprovals: 1, approvers: [$bob]);
        $this->loginAs('bob@example.com');
        self::assertTrue($this->show($task)['readyForWork']);

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/block', ['comment' => self::COMMENT]);

        self::assertResponseStatusCodeSame(200);
        self::assertFalse($this->responseJson()['readyForWork']);
        self::assertSame(1, $this->responseJson()['approvalCount'], 'Approvals are kept while blocked.');
        self::assertFalse($this->show($task)['readyForWork']);
    }

    public function testABlockedTaskWithoutApprovalRequirementIsNotReadyForWork(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, status: TaskStatus::ToDo, sprint: 'active', requiredApprovals: 0);
        $this->loginAs('bob@example.com');
        self::assertTrue($this->show($task)['readyForWork']);

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/block', ['comment' => self::COMMENT]);

        self::assertResponseStatusCodeSame(200);
        self::assertFalse($this->responseJson()['readyForWork']);
    }

    // ---------------------------------------------------------------- route shape and errors

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherMethods(): iterable
    {
        yield 'GET' => ['GET'];
        yield 'PUT' => ['PUT'];
        yield 'PATCH' => ['PATCH'];
        yield 'DELETE' => ['DELETE'];
    }

    #[DataProvider('otherMethods')]
    public function testOnlyPostBlocksATask(string $method): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, status: TaskStatus::ToDo, sprint: 'active');
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest($method, '/api/tasks/'.$task->getId().'/block', ['comment' => self::COMMENT]);

        self::assertResponseStatusCodeSame(405);
        self::assertSame([], $this->blockageRows($task));
    }

    public function testAnonymousCannotBlock(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, status: TaskStatus::ToDo, sprint: 'active');

        $this->client->jsonRequest('POST', '/api/tasks/'.$task->getId().'/block', ['comment' => self::COMMENT]);

        self::assertResponseStatusCodeSame(401);
        self::assertSame([], $this->blockageRows($task));
    }

    public function testBlockingAnUnknownTaskIsNotFound(): void
    {
        $this->register('alice@example.com', 'Alice');
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('POST', '/api/tasks/999999999/block', ['comment' => self::COMMENT]);

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- helpers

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
     * Fixture: a task with the given status, in an "active" sprint, in a "closed" sprint only, or
     * in no sprint. Optionally already blocked (by $blockedBy) and approved by $approvers.
     *
     * @param list<Developer> $approvers
     */
    private function persistTask(
        Developer $creator,
        TaskStatus $status,
        string $sprint,
        int $requiredApprovals = 0,
        array $approvers = [],
        ?Developer $blockedBy = null,
    ): Task {
        $em = $this->entityManager();
        $team = new Team('Blocking '.$this->suffix);
        $type = new TaskType('Blockable '.$this->suffix);
        $project = new Project('Task blocking '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $task = new Task('Block me', $project, $team, $type, $this->managed($creator));
        foreach ($approvers as $approver) {
            $task->approve($this->managed($approver));
        }
        if (null !== $blockedBy) {
            $task->block($this->managed($blockedBy), 'Waiting for the API');
        }
        foreach ([$team, $type, $project, $association, $task] as $entity) {
            $em->persist($entity);
        }
        if ('none' !== $sprint) {
            $sprintEntity = new Sprint($team, 1, 'Sprint 1');
            if ('closed' === $sprint) {
                $sprintEntity->close();
            }
            $em->persist($sprintEntity);
            $em->persist(SprintOccurrence::planned($sprintEntity, $task, null));
        }
        $em->flush();
        if (TaskStatus::ToDo !== $status) {
            $this->setTaskStatus($task, $status);
        }

        return $task;
    }

    private function setTaskStatus(Task $task, TaskStatus $status): void
    {
        $this->connection()->executeStatement('UPDATE task SET status = ? WHERE id = ?', [$status->value, $task->getId()]);
        $this->entityManager()->refresh($task);
    }

    private function statusOf(Task $task): string
    {
        return (string) $this->connection()->fetchOne('SELECT status FROM task WHERE id = ?', [$task->getId()]);
    }

    /**
     * Fixture: a closed blocking cycle, written as the history keeps it.
     */
    private function insertClosedBlockage(Task $task, Developer $blockedBy, Developer $unblockedBy, string $comment, string $blockedAt, string $unblockedAt): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO blockage (comment, blocked_at, unblocked_at, task_id, blocked_by_id, unblocked_by_id) VALUES (?, ?, ?, ?, ?, ?)',
            [$comment, $blockedAt, $unblockedAt, $task->getId(), $blockedBy->getId(), $unblockedBy->getId()],
        );
    }

    /**
     * The history of the task, oldest first. "blocked_epoch" is the blocking date in seconds (UTC).
     *
     * @return list<array<string, mixed>>
     */
    private function blockageRows(Task $task): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT id, comment, blocked_by_id, unblocked_by_id, unblocked_at, EXTRACT(EPOCH FROM blocked_at) AS blocked_epoch
             FROM blockage WHERE task_id = ? ORDER BY blocked_at, id',
            [$task->getId()],
        );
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
