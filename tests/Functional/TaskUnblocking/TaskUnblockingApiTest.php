<?php

namespace App\Tests\Functional\TaskUnblocking;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Project;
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
 * TASK 042: unblocking a task through the API.
 *
 * Contract (the implementer must satisfy it):
 * - POST /api/tasks/{id}/unblock (authenticated, route name "api_task_unblock",
 *   controller App\Controller\Api\TaskUnblockController), optional JSON body:
 *     no body, "{}" or {"assignment": null}  -> no choice
 *     {"assignment": "self"}                  -> the caller assigns himself, then unblocks
 *     {"assignment": "replace_first"}         -> the FIRST assignee is replaced by the caller
 *   Any other value (unknown string, wrong case, non-string) -> 422 {"error"}, nothing changes.
 * - Order of the checks: 401 (anonymous), 404 (unknown task), 422 (bad body), 409 task_not_blocked,
 *   409 assignment_choice_required, then the unblocking.
 * - 200: the task JSON (same shape as GET /api/tasks/{id}, App\Service\Task\TaskViewFactory):
 *   "blocked" false, "status" unchanged (the pre-block one), "readyForWork" recomputed,
 *   "assignees" after the assignment choice, "approvalCount" unchanged.
 * - 409 {"error", "code": "task_not_blocked"}: the task is not blocked. Nothing changes.
 * - 409 {"error", "code": "assignment_choice_required", "options": [...]}: the caller is not an
 *   assignee and gave no choice. options is ["self", "replace_first"] when the task has assignees,
 *   ["self"] when it has none. Nothing changes (the blockage stays active).
 * - "replace_first" on a task without assignees: 409 assignment_choice_required with options ["self"].
 * - Blockage history (table "blockage", written by the service App\Service\Task\TaskUnblocking):
 *   the closed row keeps blocked_by_id, blocked_at and comment, and gets unblocked_by_id = caller
 *   and unblocked_at.
 * - A deactivated sole assignee is replaced by "replace_first" from another developer; the
 *   other assignees (if any) are kept, in order; the caller takes the place of the replaced first
 *   assignee (TASK 194).
 *
 * The blocked tasks are created directly through the entities (Task::block()): the blocking
 * endpoint is specified separately.
 */
final class TaskUnblockingApiTest extends WebTestCase
{
    use TaskViewComparisonTrait;

    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---------------------------------------------------------------- assignee unblocks

    public function testAnAssigneeUnblocksWithoutAnyBodyAndTheTaskIsNotBlockedAnymore(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, assignees: [$bob]);
        $this->loginAs('bob@example.com');

        $json = $this->unblock($task);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertFalse($json['blocked']);
        self::assertSame('todo', $json['status']);
        self::assertSame([$bob->getId()], array_column($json['assignees'], 'id'));
        self::assertTaskViewSameAsDetail($json, $this->show($task));
        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function noChoiceBodies(): iterable
    {
        yield 'no body' => [''];
        yield 'empty object' => ['{}'];
        yield 'null assignment' => ['{"assignment":null}'];
    }

    #[DataProvider('noChoiceBodies')]
    public function testAnAssigneeUnblocksWhateverTheBodyWithoutAChoice(string $content): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, assignees: [$bob]);
        $this->loginAs('bob@example.com');

        $json = $this->unblock($task, $content);

        self::assertResponseStatusCodeSame(200);
        self::assertFalse($json['blocked']);
        self::assertSame([$bob->getId()], array_column($json['assignees'], 'id'));
    }

    public function testTheStatusInProgressIsRestored(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, assignees: [$bob], status: TaskStatus::InProgress);
        $this->loginAs('bob@example.com');

        $json = $this->unblock($task);

        self::assertResponseStatusCodeSame(200);
        self::assertFalse($json['blocked']);
        self::assertSame('in_progress', $json['status']);
        self::assertSame('in_progress', $this->connection()->fetchOne('SELECT status FROM task WHERE id = ?', [$task->getId()]));
    }

    public function testTheBlockageIsClosedAndKeepsItsAuthorAndTimestamp(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, assignees: [$carol], blocker: $bob);
        $before = $this->blockageRow($task);
        $this->loginAs('carol@example.com');

        $this->unblock($task);

        self::assertResponseStatusCodeSame(200);
        $after = $this->blockageRow($task);
        self::assertSame((int) $bob->getId(), (int) $after['blocked_by_id']);
        self::assertSame($before['blocked_at'], $after['blocked_at']);
        self::assertSame('Waiting for the vendor', $after['comment']);
        self::assertSame((int) $carol->getId(), (int) $after['unblocked_by_id']);
        self::assertNotNull($after['unblocked_at']);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM blockage WHERE task_id = ?', [$task->getId()]));
    }

    public function testReadyForWorkIsRecomputedAfterTheUnblocking(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, assignees: [$carol], requiredApprovals: 1, approvers: [$bob]);
        $this->loginAs('carol@example.com');
        $blocked = $this->show($task);
        self::assertTrue($blocked['blocked']);
        self::assertFalse($blocked['readyForWork'], 'A blocked task is never ready for work.');
        self::assertSame(1, $blocked['approvalCount']);

        $json = $this->unblock($task);

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($json['readyForWork']);
        self::assertSame(1, $json['approvalCount']);
        self::assertTaskViewSameAsDetail($json, $this->show($task));
    }

    // ---------------------------------------------------------------- non-assignee without a choice

    public function testANonAssigneeWithoutChoiceIsAskedToChooseAndNothingChanges(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, assignees: [$carol]);
        $this->loginAs('bob@example.com');

        $json = $this->unblock($task);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('assignment_choice_required', $json['code']);
        self::assertSame(['self', 'replace_first'], $json['options']);
        self::assertArrayHasKey('error', $json);
        self::assertTrue($this->show($task)['blocked']);
        self::assertSame([$carol->getId()], $this->storedAssigneeIds($task));
        self::assertNull($this->blockageRow($task)['unblocked_at']);
    }

    public function testANonAssigneeOnATaskWithoutAssigneesIsOfferedOnlySelf(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice);
        $this->loginAs('bob@example.com');

        $json = $this->unblock($task);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('assignment_choice_required', $json['code']);
        self::assertSame(['self'], $json['options']);
        self::assertTrue($this->show($task)['blocked']);
    }

    public function testReplaceFirstOnATaskWithoutAssigneesIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice);
        $this->loginAs('bob@example.com');

        $json = $this->unblock($task, '{"assignment":"replace_first"}');

        self::assertResponseStatusCodeSame(409);
        self::assertSame('assignment_choice_required', $json['code']);
        self::assertSame(['self'], $json['options']);
        self::assertTrue($this->show($task)['blocked']);
    }

    // ---------------------------------------------------------------- choice: assign himself

    public function testAssignSelfAssignsTheCallerAtTheEndAndUnblocks(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, assignees: [$carol]);
        $this->loginAs('bob@example.com');

        $json = $this->unblock($task, '{"assignment":"self"}');

        self::assertResponseStatusCodeSame(200);
        self::assertFalse($json['blocked']);
        self::assertSame([$carol->getId(), $bob->getId()], array_column($json['assignees'], 'id'));
        self::assertSame([$carol->getId(), $bob->getId()], $this->storedAssigneeIds($task));
        self::assertSame((int) $bob->getId(), (int) $this->blockageRow($task)['unblocked_by_id']);
    }

    // ---------------------------------------------------------------- choice: replace the first assignee

    public function testReplaceFirstReplacesTheFirstAssigneeAndKeepsTheOthers(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $dave = $this->register('dave@example.com', 'Dave');
        $task = $this->persistTask($alice, assignees: [$carol, $bob]);
        $this->loginAs('dave@example.com');

        $json = $this->unblock($task, '{"assignment":"replace_first"}');

        self::assertResponseStatusCodeSame(200);
        self::assertFalse($json['blocked']);
        self::assertSame([$dave->getId(), $bob->getId()], array_column($json['assignees'], 'id'));
        self::assertSame([$dave->getId(), $bob->getId()], $this->storedAssigneeIds($task));
        self::assertTaskViewSameAsDetail($json, $this->show($task));
    }

    public function testReplaceFirstWithASingleAssigneeLeavesTheCallerAsTheOnlyOne(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, assignees: [$carol]);
        $this->loginAs('bob@example.com');

        $json = $this->unblock($task, '{"assignment":"replace_first"}');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([$bob->getId()], array_column($json['assignees'], 'id'));
        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
    }

    public function testADeactivatedSoleAssigneeIsReplacedByAnotherDeveloper(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, assignees: [$carol]);
        $this->deactivate($carol);
        $this->loginAs('bob@example.com');

        // Without a choice, the caller is offered to replace the (deactivated) first assignee.
        $refused = $this->unblock($task);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(['self', 'replace_first'], $refused['options']);

        $json = $this->unblock($task, '{"assignment":"replace_first"}');

        self::assertResponseStatusCodeSame(200);
        self::assertFalse($json['blocked']);
        self::assertSame([$bob->getId()], array_column($json['assignees'], 'id'));
        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
    }

    // ---------------------------------------------------------------- not blocked

    public function testUnblockingATaskThatIsNotBlockedIsAnError(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, assignees: [$bob], blocked: false);
        $this->loginAs('bob@example.com');

        $json = $this->unblock($task);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('task_not_blocked', $json['code']);
        self::assertArrayHasKey('error', $json);
        self::assertFalse($this->show($task)['blocked']);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM blockage WHERE task_id = ?', [$task->getId()]));
    }

    public function testASecondUnblockingIsAnErrorAndKeepsTheFirstUnblocker(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, assignees: [$bob, $carol]);
        $this->loginAs('bob@example.com');
        $this->unblock($task);
        self::assertResponseStatusCodeSame(200);
        $closed = $this->blockageRow($task);

        $json = $this->unblock($task, '{"assignment":"replace_first"}');

        self::assertResponseStatusCodeSame(409);
        self::assertSame('task_not_blocked', $json['code']);
        self::assertSame([$bob->getId(), $carol->getId()], $this->storedAssigneeIds($task));
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM blockage WHERE task_id = ?', [$task->getId()]));
        self::assertSame($closed, $this->blockageRow($task));
    }

    // ---------------------------------------------------------------- archived (TASK 147)

    /*
     * Common scenario: a task blocked in an active sprint stays blocked when the sprint is closed
     * (TASK 043), goes back to the backlog and is then archived (deleted after having taken part
     * in a sprint). The state is built directly through the entities: blocked, then archived.
     * An archived task is read only (TASK 118): unblocking is refused with 409 task_archived.
     */

    public function testAnAssigneeCannotUnblockAnArchivedTask(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, assignees: [$bob], status: TaskStatus::InProgress, archived: true);
        $this->loginAs('bob@example.com');

        $json = $this->unblock($task);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('task_archived', $json['code']);
        self::assertArrayHasKey('error', $json);
        self::assertTrue($this->show($task)['blocked']);
        self::assertNull($this->blockageRow($task)['unblocked_at']);
        self::assertNull($this->blockageRow($task)['unblocked_by_id']);
        self::assertSame('in_progress', $this->connection()->fetchOne('SELECT status FROM task WHERE id = ?', [$task->getId()]));
        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function assignmentChoices(): iterable
    {
        yield 'self' => ['{"assignment":"self"}'];
        yield 'replace_first' => ['{"assignment":"replace_first"}'];
    }

    #[DataProvider('assignmentChoices')]
    public function testANonAssigneeWithAChoiceCannotUnblockAnArchivedTask(string $content): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, assignees: [$carol], archived: true);
        $this->loginAs('bob@example.com');

        $json = $this->unblock($task, $content);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('task_archived', $json['code']);
        self::assertArrayHasKey('error', $json);
        self::assertTrue($this->show($task)['blocked']);
        self::assertNull($this->blockageRow($task)['unblocked_at']);
        self::assertSame([$carol->getId()], $this->storedAssigneeIds($task));
    }

    public function testAnArchivedBlockedTaskDoesNotOfferToUnblock(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, assignees: [$bob], archived: true);
        $this->loginAs('bob@example.com');

        $json = $this->show($task);

        self::assertTrue($json['blocked']);
        self::assertFalse($json['actions']['unblock']);
    }

    public function testABlockedTaskThatIsNotArchivedStillOffersToUnblock(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, assignees: [$bob]);
        $this->loginAs('bob@example.com');

        self::assertTrue($this->show($task)['actions']['unblock']);
    }

    // ---------------------------------------------------------------- errors

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownAssignmentValues(): iterable
    {
        yield 'unknown word' => ['{"assignment":"bogus"}'];
        yield 'wrong case' => ['{"assignment":"SELF"}'];
        yield 'not a string' => ['{"assignment":1}'];
    }

    #[DataProvider('unknownAssignmentValues')]
    public function testAnUnknownAssignmentValueIsRejectedAndNothingChanges(string $content): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, assignees: [$bob]);
        $this->loginAs('bob@example.com');

        $json = $this->unblock($task, $content);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $json);
        self::assertTrue($this->show($task)['blocked']);
        self::assertNull($this->blockageRow($task)['unblocked_at']);
    }

    public function testAnonymousCannotUnblock(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, assignees: [$bob]);

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/unblock');

        self::assertResponseStatusCodeSame(401);
        self::assertNull($this->blockageRow($task)['unblocked_at']);
        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
    }

    public function testAnonymousCannotUnblockWithAChoice(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, assignees: [$bob]);

        $this->client->request('POST', '/api/tasks/'.$task->getId().'/unblock', server: ['CONTENT_TYPE' => 'application/json'], content: '{"assignment":"self"}');

        self::assertResponseStatusCodeSame(401);
        self::assertNull($this->blockageRow($task)['unblocked_at']);
        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
    }

    public function testUnblockingAnUnknownTaskIsNotFound(): void
    {
        $this->register('alice@example.com', 'Alice');
        $this->loginAs('alice@example.com');

        $this->client->request('POST', '/api/tasks/999999999/unblock');

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- helpers

    /**
     * POST /api/tasks/{id}/unblock with the given raw JSON body ('' = no body).
     *
     * @return array<mixed>
     */
    private function unblock(Task $task, string $content = ''): array
    {
        $this->client->request(
            'POST',
            '/api/tasks/'.$task->getId().'/unblock',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: $content,
        );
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
     * A task of $creator in a new team, type (associated) and project, with the given assignees
     * (in that order), approvers and status. Blocked by $blocker (default: the creator) unless
     * $blocked is false. The blocking comment is 'Waiting for the vendor'.
     *
     * @param list<Developer> $assignees
     * @param list<Developer> $approvers
     */
    private function persistTask(
        Developer $creator,
        array $assignees = [],
        TaskStatus $status = TaskStatus::ToDo,
        int $requiredApprovals = 0,
        array $approvers = [],
        bool $blocked = true,
        ?Developer $blocker = null,
        bool $archived = false,
    ): Task {
        $em = $this->entityManager();
        $team = new Team('Core '.$this->suffix);
        $type = new TaskType('Feature '.$this->suffix);
        $project = new Project('Unblocking '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $association->changeRequiredApprovals($requiredApprovals);
        $task = new Task('Wait for the vendor', $project, $team, $type, $this->managed($creator));
        foreach ($assignees as $assignee) {
            $task->assign($this->managed($assignee));
        }
        foreach ($approvers as $approver) {
            $task->approve($this->managed($approver));
        }
        (new \ReflectionProperty(Task::class, 'status'))->setValue($task, $status);
        if ($blocked) {
            $task->block($this->managed($blocker ?? $creator), 'Waiting for the vendor');
        }
        if ($archived) {
            $task->archive($this->managed($creator), 'No longer needed');
        }
        foreach ([$team, $type, $project, $association, $task] as $entity) {
            $em->persist($entity);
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

    /**
     * The (only) blockage row of the task, as stored.
     *
     * @return array<string, mixed>
     */
    private function blockageRow(Task $task): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT blocked_by_id, blocked_at, comment, unblocked_by_id, unblocked_at FROM blockage WHERE task_id = ?',
            [$task->getId()],
        );
        self::assertIsArray($row, 'The task has no blockage.');

        return $row;
    }

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, self::PASSWORD);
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
