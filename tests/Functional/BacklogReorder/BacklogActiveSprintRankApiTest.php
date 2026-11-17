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
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 093: through PUT /api/tasks/{id}/backlog-position, the rank (backlogPosition) of a task in
 * an active sprint never changes when other tasks are moved, a move only writes the positions that
 * must change (the tasks hidden by the backlog filters keep theirs), the new order is the one every
 * developer gets from GET /api/teams/{id}/backlog, and a move that cannot respect the positions of
 * the active sprint tasks (no free integer between two of them) is refused with 409 {"error"},
 * nothing changed. See tests/Integration/BacklogReorder/BacklogActiveSprintRankTest.php.
 */
final class BacklogActiveSprintRankApiTest extends WebTestCase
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

    /** Example of the spec: A in an active sprint at 0, C moved before A: A stays at 0. */
    public function testTheActiveSprintTaskKeepsItsRankWhenAnotherTaskIsMovedBeforeIt(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        [$a, $b, $c] = $this->persistTasks($core, [0, 1, 2], $alice);
        $this->putInActiveSprint($core, [$a]);
        $this->loginAs('alice@example.com');

        $this->move($c, ['beforeTaskId' => $a->getId()]);

        self::assertResponseStatusCodeSame(200);
        $items = $this->responseJson()['items'];
        self::assertSame([$c->getId(), $a->getId(), $b->getId()], array_column($items, 'id'));
        $returned = array_column($items, 'backlogPosition', 'id');
        self::assertSame(0, $returned[$a->getId()]);
        self::assertSame(1, $returned[$b->getId()]);
        self::assertSame([0, 1], $this->storedPositions([$a, $b]));
    }

    public function testTheActiveSprintTaskKeepsItsRankWhenCrossed(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        [$x, $s, $y] = $this->persistTasks($core, [0, 1, 2], $alice);
        $this->putInActiveSprint($core, [$s]);
        $this->loginAs('alice@example.com');

        $this->move($x, ['position' => 'bottom']);
        self::assertResponseStatusCodeSame(200);
        $this->move($y, ['position' => 'top']);
        self::assertResponseStatusCodeSame(200);
        $this->move($x, ['beforeTaskId' => $s->getId()]);
        self::assertResponseStatusCodeSame(200);

        self::assertSame([$y->getId(), $x->getId(), $s->getId()], array_column($this->responseJson()['items'], 'id'));
        self::assertSame([1], $this->storedPositions([$s]));
    }

    public function testTheNewOrderIsSeenByAnotherDeveloperAfterReloading(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $core = $this->persistTeam('Core');
        [$a, $s, $b, $c] = $this->persistTasks($core, [0, 10, 20, 30], $alice);
        $this->putInActiveSprint($core, [$s]);
        $this->loginAs('alice@example.com');

        $this->move($c, ['beforeTaskId' => $a->getId()]);
        self::assertResponseStatusCodeSame(200);

        $this->loginAs('bob@example.com');
        $this->client->request('GET', '/api/teams/'.$core->getId().'/backlog?includeInActiveSprint=true');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            [$c->getId(), $a->getId(), $s->getId(), $b->getId()],
            array_column($this->responseJson()['items'], 'id'),
        );
        self::assertSame([10], $this->storedPositions([$s]));
    }

    public function testHiddenTasksKeepTheirPositionWhenAShownTaskIsMoved(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        $v1 = $this->persistTask($core, 0, $alice);
        $done = $this->persistTask($core, 10, $alice, done: true);
        $v2 = $this->persistTask($core, 20, $alice);
        $sprint = $this->persistTask($core, 30, $alice);
        $v3 = $this->persistTask($core, 40, $alice);
        $this->putInActiveSprint($core, [$sprint]);
        $this->loginAs('alice@example.com');

        // The default view shows v1, v2, v3: v3 is dropped before v2.
        $this->move($v3, ['beforeTaskId' => $v2->getId()]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([0, 10, 20, 30], $this->storedPositions([$v1, $done, $v2, $sprint]));
        self::assertSame(
            [$v1->getId(), $done->getId(), $v3->getId(), $v2->getId(), $sprint->getId()],
            array_column($this->responseJson()['items'], 'id'),
        );
    }

    public function testAMoveBetweenTwoAdjacentActiveSprintTasksIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $core = $this->persistTeam('Core');
        [$s1, $s2, $c] = $this->persistTasks($core, [0, 1, 2], $alice);
        $this->putInActiveSprint($core, [$s1, $s2]);
        $this->loginAs('alice@example.com');

        $this->move($c, ['beforeTaskId' => $s2->getId()]);
        self::assertResponseStatusCodeSame(409);
        self::assertIsString($this->responseJson()['error'] ?? null);
        // TASK 188: machine code translated by the frontend.
        self::assertSame('backlog_move_impossible', $this->responseJson()['code'] ?? null);

        $this->move($c, ['afterTaskId' => $s1->getId()]);
        self::assertResponseStatusCodeSame(409);

        self::assertSame([0, 1, 2], $this->storedPositions([$s1, $s2, $c]));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $body
     */
    private function move(Task $task, array $body): void
    {
        $this->client->jsonRequest('PUT', '/api/tasks/'.$task->getId().'/backlog-position', $body);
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

    private function type(): TaskType
    {
        if (null === $this->type) {
            $this->type = new TaskType('Feature '.$this->suffix);
            $this->entityManager()->persist($this->type);
            $this->entityManager()->flush();
        }

        return $this->type;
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

    private function persistTask(Team $team, int $position, Developer $creator, bool $done = false): Task
    {
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $task = new Task('Task at '.$position, $project, $team, $this->type(), $creator);
        $task->setBacklogPosition($position);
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
    private function putInActiveSprint(Team $team, array $tasks): Sprint
    {
        ++$this->sprintNumber;
        $sprint = new Sprint($team, $this->sprintNumber, 'Sprint '.$this->sprintNumber.' '.$this->suffix);
        $this->entityManager()->persist($sprint);
        foreach ($tasks as $task) {
            $this->entityManager()->persist(SprintOccurrence::planned($sprint, $task, null));
        }
        $this->entityManager()->flush();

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
