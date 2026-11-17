<?php

namespace App\Tests\Functional\BacklogReorder;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 036: reordering the team backlog through the API.
 *
 * - PUT /api/tasks/{id}/backlog-position (authenticated), JSON body with EXACTLY ONE of:
 *   {"position": "top"|"bottom"}, {"beforeTaskId": int}, {"afterTaskId": int}.
 *   -> 200 {"items": [{"id", "backlogPosition"}]}: the positions of the task's team backlog
 *   after the move (the team's non-archived tasks, every status), ordered by backlogPosition ASC.
 *   - Any authenticated developer may reorder (membership not required).
 *   - "top": backlogPosition = (minimum of the team's non-archived positions) - 1;
 *     "bottom": (maximum) + 1. Already first / last: unchanged. Other tasks keep their relative
 *     order; archived tasks keep their position and are not listed.
 *   - "beforeTaskId" / "afterTaskId": the task is placed immediately before / after the reference
 *     task, in the team backlog order. The reference task may be in an active sprint.
 *   - 422 {"error"} or a validation error, nothing changed: body not an object with exactly one
 *     target; position not "top" or "bottom"; beforeTaskId / afterTaskId not an integer (or
 *     null); several targets at once; reference in another team, archived, or the task itself.
 *   - 404 for an unknown task. The reference: 404 or 422 when unknown (see the ambiguity
 *     noted in the test).
 *   - 409 {"error"}: the moved task takes part in an active sprint, or is archived. Nothing changes.
 *     A task whose sprints are all closed may move.
 * - Anonymous: 401 JSON of the firewall.
 */
final class BacklogReorderApiTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private string $suffix;
    private int $sprintNumber = 0;
    private ?TaskType $type = null;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---------------------------------------------------------------- access

    public function testAnonymousReorderIsRejected(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $a = $this->persistTask($core, 0, $alice);
        $b = $this->persistTask($core, 10, $alice);

        $this->client->jsonRequest('PUT', '/api/tasks/'.$b->getId().'/backlog-position', ['position' => 'top']);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([0, 10], $this->storedPositions([$a, $b]));
    }

    public function testAnyDeveloperMayReorderWithoutBeingAMember(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $core = $this->persistTeam('Core');
        $a = $this->persistTask($core, 0, $alice);
        $b = $this->persistTask($core, 10, $alice);
        $this->loginAs('bob@example.com');

        $this->move($b, ['position' => 'top']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            [['id' => $b->getId(), 'backlogPosition' => -1], ['id' => $a->getId(), 'backlogPosition' => 0]],
            $this->responseJson()['items'],
        );
    }

    public function testAnUnknownTaskIsNotFound(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $this->persistTask($core, 0, $alice);
        $this->loginAs('alice@example.com');

        $this->client->jsonRequest('PUT', '/api/tasks/999999999/backlog-position', ['position' => 'top']);

        self::assertResponseStatusCodeSame(404);
        self::assertArrayHasKey('error', $this->responseJson());
    }

    // ---------------------------------------------------------------- top / bottom

    public function testMoveToTopReturnsTheTeamBacklogOrdered(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        [$a, $b, $c, $d] = $this->persistTasks($core, [0, 10, 20, 30], $alice);
        $this->loginAs('alice@example.com');

        $this->move($c, ['position' => 'top']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            ['id' => $c->getId(), 'backlogPosition' => -1],
            ['id' => $a->getId(), 'backlogPosition' => 0],
            ['id' => $b->getId(), 'backlogPosition' => 10],
            ['id' => $d->getId(), 'backlogPosition' => 30],
        ], $this->responseJson()['items']);
        self::assertSame([-1, 0, 10, 30], $this->storedPositions([$c, $a, $b, $d]));
    }

    public function testMoveToBottomReturnsTheTeamBacklogOrdered(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        [$a, $b, $c] = $this->persistTasks($core, [0, 10, 20], $alice);
        $this->loginAs('alice@example.com');

        $this->move($a, ['position' => 'bottom']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            ['id' => $b->getId(), 'backlogPosition' => 10],
            ['id' => $c->getId(), 'backlogPosition' => 20],
            ['id' => $a->getId(), 'backlogPosition' => 21],
        ], $this->responseJson()['items']);
    }

    public function testMoveToTopOfTheFirstTaskKeepsEveryPosition(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        [$a, $b] = $this->persistTasks($core, [-5, 10], $alice);
        $this->loginAs('alice@example.com');

        $this->move($a, ['position' => 'top']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([-5, 10], $this->storedPositions([$a, $b]));
        self::assertSame([
            ['id' => $a->getId(), 'backlogPosition' => -5],
            ['id' => $b->getId(), 'backlogPosition' => 10],
        ], $this->responseJson()['items']);
    }

    // ---------------------------------------------------------------- before / after

    public function testMoveBeforeAndAfterAReference(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        [$a, $b, $c, $d] = $this->persistTasks($core, [0, 10, 20, 30], $alice);
        $this->loginAs('alice@example.com');

        $this->move($d, ['beforeTaskId' => $b->getId()]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            [$a->getId(), $d->getId(), $b->getId(), $c->getId()],
            array_column($this->responseJson()['items'], 'id'),
        );

        $this->move($a, ['afterTaskId' => $c->getId()]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            [$d->getId(), $b->getId(), $c->getId(), $a->getId()],
            array_column($this->responseJson()['items'], 'id'),
        );

        $positions = array_column($this->responseJson()['items'], 'backlogPosition');
        self::assertSame($this->sorted($positions), $positions, 'Items are ordered by backlogPosition ASC.');
        self::assertSame(array_values(array_unique($positions)), $positions, 'Positions are unique.');
    }

    public function testTheReturnedPositionsMatchTheStoredOnes(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        [$a, $b, $c] = $this->persistTasks($core, [0, 1, 2], $alice);
        $this->loginAs('alice@example.com');

        $this->move($c, ['beforeTaskId' => $a->getId()]);

        self::assertResponseStatusCodeSame(200);
        foreach ($this->responseJson()['items'] as $item) {
            self::assertSame(
                (int) $item['backlogPosition'],
                (int) $this->connection()->fetchOne('SELECT backlog_position FROM task WHERE id = ?', [$item['id']]),
            );
        }
    }

    // ---------------------------------------------------------------- visibility

    public function testArchivedTasksAreNotListedAndKeepTheirPosition(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        [$a, $b] = $this->persistTasks($core, [0, 10], $alice);
        $archived = $this->persistTask($core, 5, $alice, archived: true);
        $this->loginAs('alice@example.com');

        $this->move($b, ['position' => 'top']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            [$b->getId(), $a->getId()],
            array_column($this->responseJson()['items'], 'id'),
        );
        self::assertSame([5], $this->storedPositions([$archived]));
    }

    public function testDoneTasksAndTasksInAnActiveSprintAreListedAndKeepTheirRelativeOrder(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $v1 = $this->persistTask($core, 0, $alice);
        $h1 = $this->persistTask($core, 1, $alice, done: true);
        $v2 = $this->persistTask($core, 2, $alice);
        $h2 = $this->persistTask($core, 3, $alice);
        $this->putInActiveSprint($core, [$h2]);
        $this->loginAs('alice@example.com');

        // v2 goes before v1: h1 and h2 must not move relative to each other or to v1/v2.
        $this->move($v2, ['beforeTaskId' => $v1->getId()]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            [$v2->getId(), $v1->getId(), $h1->getId(), $h2->getId()],
            array_column($this->responseJson()['items'], 'id'),
        );
    }

    /**
     * TASK 116, DoD: A, B(Done), C; A goes to the end. B (hidden by default) keeps its position.
     *
     * @return iterable<string, array{string}>
     */
    public static function toTheEndBodies(): iterable
    {
        yield 'bottom' => ['bottom'];
        yield 'after the last task' => ['after'];
    }

    #[DataProvider('toTheEndBodies')]
    public function testMovingATaskToTheEndKeepsThePositionOfAHiddenDoneTask(string $kind): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $a = $this->persistTask($core, 0, $alice);
        $b = $this->persistTask($core, 1, $alice, done: true);
        $c = $this->persistTask($core, 2, $alice);
        $this->loginAs('alice@example.com');

        $this->move($a, 'bottom' === $kind ? ['position' => 'bottom'] : ['afterTaskId' => $c->getId()]);

        self::assertResponseStatusCodeSame(200);
        $items = $this->responseJson()['items'];
        self::assertSame([$b->getId(), $c->getId(), $a->getId()], array_column($items, 'id'));
        self::assertSame(['id' => $b->getId(), 'backlogPosition' => 1], $items[0]);
        self::assertSame([1, 2], $this->storedPositions([$b, $c]));
    }

    /** Packed positions: the room for the moved task is not taken from the hidden Done task. */
    public function testMovingNextToAHiddenDoneTaskKeepsItsPosition(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $a = $this->persistTask($core, 0, $alice);
        $b = $this->persistTask($core, 1, $alice, done: true);
        $c = $this->persistTask($core, 2, $alice);
        $d = $this->persistTask($core, 3, $alice);
        $this->loginAs('alice@example.com');

        $this->move($d, ['afterTaskId' => $a->getId()]);

        self::assertResponseStatusCodeSame(200);
        $items = $this->responseJson()['items'];
        self::assertSame([$a->getId(), $d->getId(), $b->getId(), $c->getId()], array_column($items, 'id'));
        self::assertSame([1], $this->storedPositions([$b]));
        $positions = array_column($items, 'backlogPosition');
        self::assertSame(array_values(array_unique($positions)), $positions, 'Positions are unique.');

        $this->move($c, ['beforeTaskId' => $b->getId()]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            [$a->getId(), $d->getId(), $c->getId(), $b->getId()],
            array_column($this->responseJson()['items'], 'id'),
        );
        self::assertSame([1], $this->storedPositions([$b]));
    }

    public function testAnActiveSprintTaskIsAValidReference(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        [$a, $b, $c] = $this->persistTasks($core, [0, 1, 2], $alice);
        $this->putInActiveSprint($core, [$b]);
        $this->loginAs('alice@example.com');

        $this->move($c, ['beforeTaskId' => $b->getId()]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([$a->getId(), $c->getId(), $b->getId()], array_column($this->responseJson()['items'], 'id'));
    }

    public function testATaskWhoseSprintsAreClosedMayMove(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        [$a, $b] = $this->persistTasks($core, [0, 10], $alice);
        $this->putInActiveSprint($core, [$b], closed: true);
        $this->loginAs('alice@example.com');

        $this->move($b, ['position' => 'top']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([$b->getId(), $a->getId()], array_column($this->responseJson()['items'], 'id'));
    }

    // ---------------------------------------------------------------- refusals

    public function testATaskInAnActiveSprintCannotBeMoved(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        [$a, $b, $c] = $this->persistTasks($core, [0, 10, 20], $alice);
        $this->putInActiveSprint($core, [$b]);
        $this->loginAs('alice@example.com');

        $this->move($b, ['position' => 'top']);
        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        // TASK 188: machine code translated by the frontend.
        self::assertSame('task_locked_in_active_sprint', $this->responseJson()['code'] ?? null);

        $this->move($b, ['afterTaskId' => $c->getId()]);
        self::assertResponseStatusCodeSame(409);

        self::assertSame([0, 10, 20], $this->storedPositions([$a, $b, $c]));
    }

    public function testAnArchivedTaskCannotBeMoved(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        [$a, $b] = $this->persistTasks($core, [0, 10], $alice);
        $archived = $this->persistTask($core, 5, $alice, archived: true);
        $this->loginAs('alice@example.com');

        $this->move($archived, ['beforeTaskId' => $a->getId()]);

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame('task_archived', $this->responseJson()['code'] ?? null);
        self::assertSame([0, 10, 5], $this->storedPositions([$a, $b, $archived]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidReferences(): iterable
    {
        foreach (['beforeTaskId', 'afterTaskId'] as $key) {
            yield $key.', other team' => [$key, 'otherTeam'];
            yield $key.', archived' => [$key, 'archived'];
            yield $key.', itself' => [$key, 'itself'];
        }
    }

    #[DataProvider('invalidReferences')]
    public function testAnInvalidReferenceIsRefusedWith422(string $key, string $case): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        [$a, $b] = $this->persistTasks($core, [0, 10], $alice);
        $otherTeam = $this->persistTask($platform, 5, $alice);
        $archived = $this->persistTask($core, 15, $alice, archived: true);
        $reference = match ($case) {
            'otherTeam' => $otherTeam,
            'archived' => $archived,
            'itself' => $b,
        };
        $this->loginAs('alice@example.com');

        $this->move($b, [$key => $reference->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('invalid_backlog_reference', $this->responseJson()['code'] ?? null);
        self::assertSame([0, 10], $this->storedPositions([$a, $b]));
        self::assertSame([5], $this->storedPositions([$otherTeam]));
        self::assertSame([15], $this->storedPositions([$archived]));
    }

    public function testAnUnknownReferenceIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        [$a, $b] = $this->persistTasks($core, [0, 10], $alice);
        $this->loginAs('alice@example.com');

        // Ambiguity: the brief allows 404 or 422 for an unknown reference; both are accepted.
        $this->move($b, ['beforeTaskId' => 999999999]);

        self::assertContains($this->client->getResponse()->getStatusCode(), [404, 422]);
        self::assertSame([0, 10], $this->storedPositions([$a, $b]));
    }

    /**
     * Bodies that do not contain exactly one target. The reference ids are filled in by the test
     * (a reference to another task of the same team, so that only the body shape is refused).
     *
     * @return iterable<string, array{string}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'empty body' => ['empty'];
        yield 'unknown position' => ['unknownPosition'];
        yield 'position not a string' => ['intPosition'];
        yield 'position and a null reference' => ['positionAndNullReference'];
        yield 'position and a reference' => ['positionAndReference'];
        yield 'before and after' => ['beforeAndAfter'];
        yield 'null reference' => ['nullReference'];
        yield 'unknown key only' => ['unknownKey'];
    }

    #[DataProvider('invalidBodies')]
    public function testAnInvalidOrAmbiguousBodyIsRefusedWith422(string $case): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        [$a, $b] = $this->persistTasks($core, [0, 10], $alice);
        $this->loginAs('alice@example.com');

        $body = match ($case) {
            'empty' => [],
            'unknownPosition' => ['position' => 'middle'],
            'intPosition' => ['position' => 1],
            'positionAndNullReference' => ['position' => 'top', 'beforeTaskId' => null],
            'positionAndReference' => ['position' => 'top', 'beforeTaskId' => $a->getId()],
            'beforeAndAfter' => ['beforeTaskId' => $a->getId(), 'afterTaskId' => $a->getId()],
            'nullReference' => ['beforeTaskId' => null],
            'unknownKey' => ['target' => 'top'],
        };

        $this->move($b, $body);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([0, 10], $this->storedPositions([$a, $b]));
    }

    /**
     * TASK 174: a body that is not valid JSON, or not a JSON object, is the documented 422
     * {"error"}, not the 400 of the framework.
     *
     * @return iterable<string, array{string}>
     */
    public static function malformedBodies(): iterable
    {
        yield 'invalid JSON' => ['{'];
        yield 'JSON string' => ['"top"'];
        yield 'JSON number' => ['42'];
    }

    #[DataProvider('malformedBodies')]
    public function testAMalformedBodyIsRefusedWith422(string $content): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        [$a, $b] = $this->persistTasks($core, [0, 10], $alice);
        $this->loginAs('alice@example.com');

        $this->client->request('PUT', '/api/tasks/'.$b->getId().'/backlog-position', server: ['CONTENT_TYPE' => 'application/json'], content: $content);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertSame([0, 10], $this->storedPositions([$a, $b]));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $body
     */
    private function move(Task $task, array $body): void
    {
        $this->client->jsonRequest('PUT', '/api/tasks/'.$task->getId().'/backlog-position', $body);
    }

    /**
     * @param list<int> $values
     *
     * @return list<int>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    /**
     * @param list<Task> $tasks
     *
     * @return list<int>
     */
    private function storedPositions(array $tasks): array
    {
        return array_map(
            fn (Task $task): int => (int) $this->connection()->fetchOne('SELECT backlog_position FROM task WHERE id = ?', [$task->getId()]),
            $tasks,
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

    private function persistTeam(string $name): Team
    {
        $team = new Team($name);
        $this->entityManager()->persist($team);
        $this->entityManager()->flush();

        return $team;
    }

    /**
     * One task type per test (created on first use). Its name gets a random suffix so that it
     * never collides with seeded or other types. Only called before any request: the entities
     * of the test are managed by the test's entity manager.
     */
    private function type(): TaskType
    {
        return $this->type ??= $this->persistType();
    }

    private function persistType(): TaskType
    {
        $type = new TaskType('Feature '.$this->suffix);
        $this->entityManager()->persist($type);
        $this->entityManager()->flush();

        return $type;
    }

    /**
     * @param list<int> $positions
     *
     * @return list<Task>
     */
    private function persistTasks(Team $team, array $positions, Developer $creator): array
    {
        return array_map(fn (int $position): Task => $this->persistTask($team, $position, $creator), $positions);
    }

    /** Each task gets its own project (unique random name). */
    private function persistTask(Team $team, int $position, Developer $creator, bool $archived = false, bool $done = false): Task
    {
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $task = new Task('Task at '.$position, $project, $team, $this->type(), $creator);
        $task->setBacklogPosition($position);
        if ($archived) {
            $task->archive();
        }
        $this->entityManager()->persist($project);
        $this->entityManager()->persist($task);
        $this->entityManager()->flush();
        if ($done) {
            $this->connection()->executeStatement("UPDATE task SET status = 'done' WHERE id = ?", [$task->getId()]);
        }

        return $task;
    }

    /**
     * @param list<Task> $tasks
     */
    private function putInActiveSprint(Team $team, array $tasks, bool $closed = false): Sprint
    {
        ++$this->sprintNumber;
        $sprint = new Sprint($team, $this->sprintNumber, 'Sprint '.$this->sprintNumber.' '.$this->suffix);
        $this->entityManager()->persist($sprint);
        foreach ($tasks as $task) {
            $this->entityManager()->persist(SprintOccurrence::planned($sprint, $task, null));
        }
        $this->entityManager()->flush();
        if ($closed) {
            $sprint->close();
            $this->entityManager()->flush();
        }

        return $sprint;
    }

    /**
     * @return array<string, mixed>
     */
    private function responseJson(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
