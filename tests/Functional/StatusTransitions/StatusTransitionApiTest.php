<?php

namespace App\Tests\Functional\StatusTransitions;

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
 * TASK 040: task status transitions through the API.
 *
 * - PUT /api/tasks/{id}/status (authenticated), body {"status": "todo" | "in_progress" | "done"}.
 *   Any developer may move any task. 200 with the task JSON (same shape as GET /api/tasks/{id},
 *   "status" updated).
 * - Allowed: To do -> In progress, In progress -> To do, In progress -> Done, and, only while the
 *   task takes part in an active sprint, Done -> In progress and Done -> To do.
 * - Forbidden (409 {"error"}, nothing changed): To do -> Done, any status to itself, Done -> any
 *   status when the task is not in an active sprint (closed sprint, or no sprint at all), any
 *   status change of a blocked task.
 * - Auto-assignment: To do -> In progress on a task without assignee assigns the developer making
 *   the change (appended last). With assignees already, nothing changes. No other transition
 *   assigns anybody.
 * - TASK 119 (product rule to validate): a status change is only allowed while the task takes
 *   part in an active sprint. Outside of it (backlog, or closed sprints only), a To do or In
 *   progress task cannot move: 409 {"error", "code": "status_transition_outside_active_sprint"},
 *   nothing changed (no auto-assignment). Checked after the blocking and the allowed pairs (a
 *   blocked task or a forbidden pair keeps its own refusal); a Done task keeps the reopening
 *   refusal above. The detail's actions.statusTargets is then empty.
 * - Invalid body (not a JSON object, "status" missing or not one of the three values) -> 422
 *   {"error"}, nothing changed.
 * - Anonymous -> 401; unknown task -> 404 {"error"}; nothing changed.
 */
final class StatusTransitionApiTest extends WebTestCase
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

    // ---------------------------------------------------------------- allowed transitions

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function allowedTransitions(): iterable
    {
        yield 'To do to In progress' => ['todo', 'in_progress'];
        yield 'In progress to To do' => ['in_progress', 'todo'];
        yield 'In progress to Done' => ['in_progress', 'done'];
        yield 'Done to In progress in an active sprint' => ['done', 'in_progress'];
        yield 'Done to To do in an active sprint' => ['done', 'todo'];
    }

    #[DataProvider('allowedTransitions')]
    public function testAllowedTransitionsAreApplied(string $from, string $to): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, $from, sprints: ['active'], assignees: [$alice]);
        $this->loginAs('bob@example.com');

        $json = $this->changeStatus($task, $to);

        self::assertSame($to, $json['status']);
        self::assertSame($to, $this->storedStatus($task));
        self::assertTaskViewSameAsDetail($json, $this->show($task));
        self::assertSame([$alice->getId()], $this->storedAssigneeIds($task), 'Only To do -> In progress may assign.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function transitionsThatNeverAssign(): iterable
    {
        yield 'In progress to To do' => ['in_progress', 'todo'];
        yield 'In progress to Done' => ['in_progress', 'done'];
        yield 'Done to In progress' => ['done', 'in_progress'];
        yield 'Done to To do' => ['done', 'todo'];
    }

    #[DataProvider('transitionsThatNeverAssign')]
    public function testOnlyToDoToInProgressAssignsTheDeveloper(string $from, string $to): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, $from, sprints: ['active']);
        $this->loginAs('bob@example.com');

        $json = $this->changeStatus($task, $to);

        self::assertSame([], $json['assignees']);
        self::assertSame([], $this->storedAssigneeIds($task));
    }

    public function testToDoToInProgressAssignsTheDeveloperWhenNobodyIsAssigned(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, 'todo', sprints: ['active']);
        $this->loginAs('bob@example.com');

        $json = $this->changeStatus($task, 'in_progress');

        self::assertSame('in_progress', $json['status']);
        self::assertSame([$bob->getId()], array_column($json['assignees'], 'id'));
        self::assertSame([$bob->getId()], $this->storedAssigneeIds($task));
        self::assertTaskViewSameAsDetail($json, $this->show($task));
    }

    public function testToDoToInProgressKeepsTheExistingAssignees(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, 'todo', sprints: ['active'], assignees: [$carol]);
        $this->loginAs('bob@example.com');

        $json = $this->changeStatus($task, 'in_progress');

        self::assertSame([$carol->getId()], array_column($json['assignees'], 'id'));
        self::assertSame([$carol->getId()], $this->storedAssigneeIds($task));
        self::assertNotContains($bob->getId(), $this->storedAssigneeIds($task));
    }

    public function testToDoToInProgressByAnAlreadyAssignedDeveloperChangesNoAssignment(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $carol = $this->register('carol@example.com', 'Carol');
        $task = $this->persistTask($alice, 'todo', sprints: ['active'], assignees: [$carol, $bob]);
        $this->loginAs('bob@example.com');

        $json = $this->changeStatus($task, 'in_progress');

        self::assertSame([$carol->getId(), $bob->getId()], array_column($json['assignees'], 'id'));
        self::assertSame([$carol->getId(), $bob->getId()], $this->storedAssigneeIds($task));
    }

    public function testATaskHavingBeenInAClosedAndAnActiveSprintCanBeReopened(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, 'done', sprints: ['closed', 'active'], assignees: [$alice]);
        $this->loginAs('alice@example.com');

        $json = $this->changeStatus($task, 'in_progress');

        self::assertSame('in_progress', $json['status']);
        self::assertSame('in_progress', $this->storedStatus($task));
    }

    // ---------------------------------------------------------------- forbidden transitions

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function forbiddenTransitions(): iterable
    {
        yield 'To do to Done' => ['todo', 'done'];
        yield 'To do to To do' => ['todo', 'todo'];
        yield 'In progress to In progress' => ['in_progress', 'in_progress'];
        yield 'Done to Done' => ['done', 'done'];
    }

    #[DataProvider('forbiddenTransitions')]
    public function testForbiddenTransitionsAreRefusedAndChangeNothing(string $from, string $to): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, $from, sprints: ['active']);
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('PUT', $this->url($task), ['status' => $to]);

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        // TASK 188: machine code translated by the frontend.
        self::assertSame('invalid_status_transition', $this->responseJson()['code'] ?? null);
        self::assertSame($from, $this->storedStatus($task));
        self::assertSame([], $this->storedAssigneeIds($task));
    }

    /**
     * Reopening a Done task requires an active sprint: a closed sprint, or no sprint at all
     * (a Done task outside any sprint is not reopened either).
     *
     * @return iterable<string, array{list<string>, string}>
     */
    public static function reopeningOutsideAnActiveSprint(): iterable
    {
        yield 'Done in a closed sprint to In progress' => [['closed'], 'in_progress'];
        yield 'Done in a closed sprint to To do' => [['closed'], 'todo'];
        yield 'Done outside any sprint to In progress' => [[], 'in_progress'];
        yield 'Done outside any sprint to To do' => [[], 'todo'];
    }

    /**
     * @param list<string> $sprints
     */
    #[DataProvider('reopeningOutsideAnActiveSprint')]
    public function testADoneTaskOutsideAnActiveSprintCannotBeReopened(array $sprints, string $to): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, 'done', sprints: $sprints);
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('PUT', $this->url($task), ['status' => $to]);

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame('reopening_outside_active_sprint', $this->responseJson()['code'] ?? null);
        self::assertSame('done', $this->storedStatus($task));
        self::assertSame([], $this->storedAssigneeIds($task));
    }

    // ---------------------------------------------------------------- outside an active sprint (TASK 119)

    /**
     * Every otherwise allowed transition of a To do or In progress task that does not take part in
     * an active sprint (backlog: no sprint at all, or closed sprints only).
     *
     * @return iterable<string, array{list<string>, string, string}>
     */
    public static function transitionsOutsideAnActiveSprint(): iterable
    {
        foreach (['in the backlog' => [], 'after a closed sprint' => ['closed']] as $where => $sprints) {
            yield 'To do to In progress '.$where => [$sprints, 'todo', 'in_progress'];
            yield 'In progress to To do '.$where => [$sprints, 'in_progress', 'todo'];
            yield 'In progress to Done '.$where => [$sprints, 'in_progress', 'done'];
        }
    }

    /**
     * @param list<string> $sprints
     */
    #[DataProvider('transitionsOutsideAnActiveSprint')]
    public function testNoStatusChangeOutsideAnActiveSprint(array $sprints, string $from, string $to): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, $from, sprints: $sprints);
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('PUT', $this->url($task), ['status' => $to]);

        self::assertResponseStatusCodeSame(409);
        $json = $this->responseJson();
        self::assertArrayHasKey('error', $json);
        self::assertIsString($json['error']);
        self::assertNotSame('', trim($json['error']));
        self::assertSame('status_transition_outside_active_sprint', $json['code'] ?? null);
        self::assertSame($from, $this->storedStatus($task));
        self::assertSame([], $this->storedAssigneeIds($task), 'A refused start does not assign the developer.');
    }

    public function testABacklogTaskCanNeitherBeStartedNorFinished(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, 'todo', assignees: [$alice]);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PUT', $this->url($task), ['status' => 'in_progress']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('status_transition_outside_active_sprint', $this->responseJson()['code'] ?? null);

        $this->client->jsonRequest('PUT', $this->url($task), ['status' => 'done']);
        self::assertResponseStatusCodeSame(409);

        self::assertSame('todo', $this->storedStatus($task), 'A backlog task stays To do.');
        self::assertSame([$alice->getId()], $this->storedAssigneeIds($task));
        self::assertSame('todo', $this->show($task)['status']);
        self::assertSame([], $this->show($task)['actions']['statusTargets'], 'The detail offers no status change outside an active sprint.');
    }

    public function testABacklogTaskInProgressCannotBeFinished(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, 'in_progress', assignees: [$alice]);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PUT', $this->url($task), ['status' => 'done']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('status_transition_outside_active_sprint', $this->responseJson()['code'] ?? null);
        self::assertSame('in_progress', $this->storedStatus($task));
        self::assertSame([$alice->getId()], $this->storedAssigneeIds($task));
    }

    public function testTheSameTaskMovesOnceItTakesPartInAnActiveSprint(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, 'todo', sprints: ['closed', 'active']);
        $this->loginAs('bob@example.com');

        $json = $this->changeStatus($task, 'in_progress');

        self::assertSame('in_progress', $json['status']);
        self::assertSame('in_progress', $this->storedStatus($task));
    }

    // ---------------------------------------------------------------- blocked tasks

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function transitionsOfABlockedTask(): iterable
    {
        yield 'To do to In progress' => ['todo', 'in_progress'];
        yield 'In progress to To do' => ['in_progress', 'todo'];
        yield 'In progress to Done' => ['in_progress', 'done'];
        yield 'Done to In progress' => ['done', 'in_progress'];
        yield 'Done to To do' => ['done', 'todo'];
    }

    #[DataProvider('transitionsOfABlockedTask')]
    public function testABlockedTaskCannotChangeStatus(string $from, string $to): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, $from, sprints: ['active'], blocked: true);
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('PUT', $this->url($task), ['status' => $to]);

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame('task_blocked', $this->responseJson()['code'] ?? null);
        self::assertSame($from, $this->storedStatus($task));
        self::assertTrue($this->show($task)['blocked'], 'The task stays blocked.');
    }

    public function testARefusedMoveOfABlockedToDoTaskDoesNotAssignTheDeveloper(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $task = $this->persistTask($alice, 'todo', sprints: ['active'], blocked: true);
        $this->loginAs('bob@example.com');

        $this->client->jsonRequest('PUT', $this->url($task), ['status' => 'in_progress']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('todo', $this->storedStatus($task));
        self::assertSame([], $this->storedAssigneeIds($task));
    }

    // ---------------------------------------------------------------- invalid bodies

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'unknown value' => [['status' => 'blocked']];
        yield 'upper case value' => [['status' => 'DONE']];
        yield 'label instead of value' => [['status' => 'In progress']];
        yield 'empty string' => [['status' => '']];
        yield 'null' => [['status' => null]];
        yield 'number' => [['status' => 2]];
        yield 'list' => [['status' => ['done']]];
        yield 'other key only' => [['state' => 'done']];
        yield 'empty object' => [[]];
    }

    /**
     * @param array<mixed> $body
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidStatusValueIsRejectedAndChangesNothing(array $body): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, 'in_progress', sprints: ['active'], assignees: [$alice]);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PUT', $this->url($task), $body);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame('in_progress', $this->storedStatus($task));
    }

    public function testANonJsonBodyIsRejected(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, 'todo', sprints: ['active']);
        $this->loginAs('alice@example.com');

        $this->client->request('PUT', $this->url($task), [], [], ['CONTENT_TYPE' => 'application/json'], '{"status": ');

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame('todo', $this->storedStatus($task));
    }

    // ---------------------------------------------------------------- errors

    public function testAnonymousCannotChangeStatus(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $task = $this->persistTask($alice, 'todo', sprints: ['active']);

        $this->client->jsonRequest('PUT', $this->url($task), ['status' => 'in_progress']);

        self::assertResponseStatusCodeSame(401);
        self::assertSame('todo', $this->storedStatus($task));
        self::assertSame([], $this->storedAssigneeIds($task));
    }

    public function testAnUnknownTaskIsNotFound(): void
    {
        $this->register('alice@example.com', 'Alice');
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PUT', '/api/tasks/999999999/status', ['status' => 'in_progress']);

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame('task_not_found', $this->responseJson()['code'] ?? null);
    }

    // ---------------------------------------------------------------- helpers

    private function url(Task $task): string
    {
        return '/api/tasks/'.$task->getId().'/status';
    }

    /**
     * @return array<string, mixed>
     */
    private function changeStatus(Task $task, string $status): array
    {
        $this->client->jsonRequest('PUT', $this->url($task), ['status' => $status]);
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
     * A task of $creator in a new team, type (associated) and project. The status is written
     * directly in the table (the transition service is not used to build fixtures). $sprints are
     * created in order ('active' or 'closed'; the task is planned in each of them). $assignees are
     * assigned in that order. $blocked blocks the task after the sprints are set up.
     *
     * @param list<string>    $sprints
     * @param list<Developer> $assignees
     */
    private function persistTask(Developer $creator, string $status, array $sprints = [], bool $blocked = false, array $assignees = []): Task
    {
        $em = $this->entityManager();
        $team = new Team('Core '.$this->suffix);
        $type = new TaskType('Feature '.$this->suffix);
        $project = new Project('Statuses '.$this->suffix);
        $association = new TeamTaskType($team, $type);
        $task = new Task('Move me', $project, $team, $type, $this->managed($creator));
        foreach ([$team, $type, $project, $association, $task] as $entity) {
            $em->persist($entity);
        }
        foreach ($assignees as $assignee) {
            $task->assign($this->managed($assignee));
        }
        $em->flush();

        foreach ($sprints as $index => $state) {
            $sprint = new Sprint($team, $index + 1, 'Sprint '.($index + 1));
            $em->persist($sprint);
            $em->persist(SprintOccurrence::planned($sprint, $task, null));
            $em->flush();
            if ('closed' === $state) {
                $sprint->close();
                $em->flush();
            }
        }

        if ($blocked) {
            $task->block($this->managed($creator), 'Waiting for the API');
            $em->flush();
        }

        $this->connection()->update('task', ['status' => $status], ['id' => $task->getId()]);
        $em->refresh($task);

        return $task;
    }

    private function storedStatus(Task $task): string
    {
        return (string) $this->connection()->fetchOne('SELECT status FROM task WHERE id = ?', [$task->getId()]);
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
