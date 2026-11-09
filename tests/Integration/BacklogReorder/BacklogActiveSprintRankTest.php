<?php

namespace App\Tests\Integration\BacklogReorder;

use App\Entity\Developer;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Task\BacklogReordering;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 093: the rank of a task in an active sprint never changes when other tasks are moved
 * (App\Service\Task\BacklogReordering, contract of TASK 036 otherwise unchanged).
 *
 * Rule chosen (the spec leaves the choice open, "contourner de façon stable"):
 * - a move only writes the positions that must change; the backlogPosition of a task in an
 *   active sprint is NEVER written, whatever the move (top, bottom, before, after), even when the
 *   moved task crosses it or is dropped right before / after it (it stays a valid reference);
 * - when there is a free integer between the new neighbours of the moved task, only the moved task
 *   changes position (hidden tasks and the other visible tasks keep theirs);
 * - otherwise, the tasks NOT in an active sprint may be shifted to make room (their relative order
 *   unchanged, positions unique);
 * - when even that is impossible (the moved task must land between two tasks in an active sprint
 *   whose positions leave no free integer), the move is refused with a \DomainException (HTTP 409)
 *   and nothing is written.
 */
final class BacklogActiveSprintRankTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private BacklogReordering $reordering;
    private string $suffix;
    private Developer $alice;
    private TaskType $type;
    private int $sprintNumber = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->reordering = self::getContainer()->get(BacklogReordering::class);
        $this->suffix = bin2hex(random_bytes(4));
        $this->alice = $this->register('alice@example.com', 'Alice');
        $this->type = $this->persistType('Feature');
    }

    /** Example of the spec: A in an active sprint at 0, C moved before A: A stays at 0. */
    public function testMovingBeforeATaskInAnActiveSprintKeepsItsPosition(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b, $c] = $this->persistTasks($core, [0, 1, 2]);
        $this->putInActiveSprint($core, [$a]);

        $this->reordering->moveBefore($c, $a, $this->alice);

        self::assertSame($this->ids([$c, $a, $b]), $this->backlogOrder($core));
        self::assertSame([0, 1], $this->storedPositions([$a, $b]));
        self::assertLessThan(0, $this->storedPositions([$c])[0]);
        $this->assertUniquePositions($core);
    }

    public function testMovingAfterATaskInAnActiveSprintKeepsItsPosition(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b, $c] = $this->persistTasks($core, [0, 1, 2]);
        $this->putInActiveSprint($core, [$c]);

        $this->reordering->moveAfter($a, $c, $this->alice);

        self::assertSame($this->ids([$b, $c, $a]), $this->backlogOrder($core));
        self::assertSame([1, 2], $this->storedPositions([$b, $c]));
        $this->assertUniquePositions($core);
    }

    public function testCrossingATaskInAnActiveSprintKeepsItsPosition(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $s, $b, $c] = $this->persistTasks($core, [0, 1, 2, 3]);
        $this->putInActiveSprint($core, [$s]);

        // a crosses s downward, then c crosses s upward.
        $this->reordering->moveAfter($a, $b, $this->alice);
        self::assertSame($this->ids([$s, $b, $a, $c]), $this->backlogOrder($core));
        self::assertSame([1], $this->storedPositions([$s]));

        $this->reordering->moveBefore($c, $s, $this->alice);
        self::assertSame($this->ids([$c, $s, $b, $a]), $this->backlogOrder($core));
        self::assertSame([1], $this->storedPositions([$s]));
        $this->assertUniquePositions($core);
    }

    public function testOtherTasksMayShiftToMakeRoomButNotTheActiveSprintOnes(): void
    {
        $core = $this->persistTeam('Core');
        // x right before the sprint task, no gap anywhere.
        [$x, $s, $b, $c] = $this->persistTasks($core, [-1, 0, 1, 2]);
        $this->putInActiveSprint($core, [$s]);

        $this->reordering->moveBefore($c, $s, $this->alice);

        self::assertSame($this->ids([$x, $c, $s, $b]), $this->backlogOrder($core));
        self::assertSame([0], $this->storedPositions([$s]));
        $this->assertUniquePositions($core);
    }

    public function testTopAndBottomKeepThePositionOfActiveSprintTasks(): void
    {
        $core = $this->persistTeam('Core');
        [$first, $a, $b, $last] = $this->persistTasks($core, [0, 1, 2, 3]);
        $this->putInActiveSprint($core, [$first, $last]);

        $this->reordering->moveToTop($b, $this->alice);
        $this->reordering->moveToBottom($a, $this->alice);

        self::assertSame($this->ids([$b, $first, $last, $a]), $this->backlogOrder($core));
        self::assertSame([0, 3], $this->storedPositions([$first, $last]));
        $this->assertUniquePositions($core);
    }

    public function testOnlyTheMovedTaskIsWrittenWhenThereIsRoom(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $hidden, $b, $sprint, $c, $d] = $this->persistTasks($core, [0, 10, 20, 30, 40, 50]);
        $this->connection->executeStatement("UPDATE task SET status = 'done' WHERE id = ?", [$hidden->getId()]);
        $this->putInActiveSprint($core, [$sprint]);

        $this->reordering->moveBefore($d, $b, $this->alice);

        self::assertSame($this->ids([$a, $hidden, $d, $b, $sprint, $c]), $this->backlogOrder($core));
        self::assertSame([0, 10, 20, 30, 40], $this->storedPositions([$a, $hidden, $b, $sprint, $c]));

        $this->reordering->moveAfter($a, $sprint, $this->alice);

        self::assertSame($this->ids([$hidden, $d, $b, $sprint, $a, $c]), $this->backlogOrder($core));
        self::assertSame([10, 20, 30, 40], $this->storedPositions([$hidden, $b, $sprint, $c]));
    }

    public function testASequenceOfMovesNeverChangesTheActiveSprintPositions(): void
    {
        $core = $this->persistTeam('Core');
        $tasks = $this->persistTasks($core, [0, 10, 20, 30, 40, 50, 60, 70]);
        $frozen = [$tasks[2], $tasks[5]];
        $this->putInActiveSprint($core, $frozen);
        $expected = $this->ids($tasks);
        $moves = [
            ['before', 7, 0], ['after', 0, 5], ['before', 3, 2], ['after', 6, 2],
            ['top', 4, null], ['bottom', 1, null], ['before', 1, 5], ['after', 3, 7],
            ['before', 0, 2], ['after', 7, 5], ['top', 6, null], ['bottom', 0, null],
        ];

        foreach ($moves as [$kind, $taskIndex, $referenceIndex]) {
            $task = $tasks[$taskIndex];
            $reference = null === $referenceIndex ? null : $tasks[$referenceIndex];
            $this->applyMove($kind, $task, $reference);
            $expected = self::expectedOrder($expected, $kind, (int) $task->getId(), $reference?->getId());

            $label = \sprintf('after %s of task #%d', $kind, $taskIndex);
            self::assertSame($expected, $this->backlogOrder($core), $label);
            self::assertSame([20, 50], $this->storedPositions($frozen), $label);
            $this->assertUniquePositions($core);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function crowdedMoves(): iterable
    {
        yield 'before the second sprint task' => ['before'];
        yield 'after the first sprint task' => ['after'];
    }

    #[DataProvider('crowdedMoves')]
    public function testAMoveBetweenTwoAdjacentActiveSprintTasksIsRefused(string $kind): void
    {
        $core = $this->persistTeam('Core');
        [$s1, $s2, $c] = $this->persistTasks($core, [0, 1, 2]);
        $this->putInActiveSprint($core, [$s1, $s2]);

        try {
            $this->applyMove($kind, $c, 'before' === $kind ? $s2 : $s1);
            self::fail('A \DomainException was expected.');
        } catch (\DomainException) {
        }

        self::assertSame([0, 1, 2], $this->storedPositions([$s1, $s2, $c]));
    }

    // ---------------------------------------------------------------- helpers

    private function applyMove(string $kind, Task $task, ?Task $reference): void
    {
        match ($kind) {
            'top' => $this->reordering->moveToTop($task, $this->alice),
            'bottom' => $this->reordering->moveToBottom($task, $this->alice),
            'before' => $this->reordering->moveBefore($task, $reference ?? throw new \LogicException(), $this->alice),
            'after' => $this->reordering->moveAfter($task, $reference ?? throw new \LogicException(), $this->alice),
        };
    }

    /**
     * @param list<int> $order
     *
     * @return list<int>
     */
    private static function expectedOrder(array $order, string $kind, int $taskId, ?int $referenceId): array
    {
        $order = array_values(array_filter($order, static fn (int $id): bool => $id !== $taskId));

        return match ($kind) {
            'top' => [$taskId, ...$order],
            'bottom' => [...$order, $taskId],
            'before', 'after' => (static function () use ($order, $kind, $taskId, $referenceId): array {
                $index = array_search($referenceId, $order, true);
                self::assertIsInt($index);
                array_splice($order, 'before' === $kind ? $index : $index + 1, 0, [$taskId]);

                return $order;
            })(),
        };
    }

    private function assertUniquePositions(Team $team): void
    {
        $positions = array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT backlog_position FROM task WHERE team_id = ? AND archived_at IS NULL',
            [$team->getId()],
        ));
        self::assertSame(\count($positions), \count(array_unique($positions)), 'Backlog positions must be unique within the team.');
    }

    /**
     * @return list<int>
     */
    private function backlogOrder(Team $team): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT id FROM task WHERE team_id = ? AND archived_at IS NULL ORDER BY backlog_position ASC, id ASC',
            [$team->getId()],
        ));
    }

    /**
     * @param list<Task> $tasks
     *
     * @return list<int>
     */
    private function storedPositions(array $tasks): array
    {
        return array_map(
            fn (Task $task): int => (int) $this->connection->fetchOne('SELECT backlog_position FROM task WHERE id = ?', [$task->getId()]),
            $tasks,
        );
    }

    /**
     * @param list<Task> $tasks
     *
     * @return list<int>
     */
    private function ids(array $tasks): array
    {
        return array_map(static fn (Task $task): int => (int) $task->getId(), $tasks);
    }

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, 'S3cret-password!');
    }

    private function persistTeam(string $name): Team
    {
        $team = new Team($name);
        $this->entityManager->persist($team);
        $this->entityManager->flush();
        $this->entityManager->persist(new TeamTaskType($team, $this->type));
        $this->entityManager->flush();

        return $team;
    }

    private function persistType(string $name): TaskType
    {
        $type = new TaskType($name.' '.$this->suffix);
        $this->entityManager->persist($type);
        $this->entityManager->flush();

        return $type;
    }

    /**
     * @param list<int> $positions
     *
     * @return list<Task>
     */
    private function persistTasks(Team $team, array $positions): array
    {
        return array_map(fn (int $position): Task => $this->persistTask($team, $position), $positions);
    }

    private function persistTask(Team $team, int $position): Task
    {
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $task = new Task('Task at '.$position, $project, $team, $this->type, $this->alice);
        $task->setBacklogPosition($position);
        $this->entityManager->persist($project);
        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return $task;
    }

    /**
     * @param list<Task> $tasks
     */
    private function putInActiveSprint(Team $team, array $tasks): Sprint
    {
        ++$this->sprintNumber;
        $sprint = new Sprint($team, $this->sprintNumber, 'Sprint '.$this->sprintNumber.' '.$this->suffix);
        $this->entityManager->persist($sprint);
        foreach ($tasks as $task) {
            $this->entityManager->persist(SprintOccurrence::planned($sprint, $task, null));
        }
        $this->entityManager->flush();

        return $sprint;
    }
}
