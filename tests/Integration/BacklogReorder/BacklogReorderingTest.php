<?php

namespace App\Tests\Integration\BacklogReorder;

use App\Domain\Task\Exception\InvalidBacklogReferenceException;
use App\Domain\Task\Exception\TaskAlreadyArchivedException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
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
 * TASK 036: reordering a team backlog (App\Service\Task\BacklogReordering).
 *
 * Contract:
 * - A team backlog = the team's NON-ARCHIVED tasks, every status (Done included) and tasks in an
 *   active sprint included, ordered by backlogPosition ASC (then id): the top task has the
 *   smallest position. Archived tasks keep their position and are ignored.
 * - BacklogReordering::moveToTop(Task $task, Developer $actor): void -- the task becomes first:
 *   position = (minimum position of the team's non-archived tasks) - 1; already first -> unchanged.
 *   No other position changes.
 * - BacklogReordering::moveToBottom(Task $task, Developer $actor): void -- the task becomes last:
 *   position = maximum + 1; already last -> unchanged. No other position changes.
 * - BacklogReordering::moveBefore(Task $task, Task $reference, Developer $actor): void -- the task
 *   is placed immediately before $reference in the backlog order;
 *   BacklogReordering::moveAfter(Task $task, Task $reference, Developer $actor): void -- immediately
 *   after. Other positions may be shifted to make room, but:
 * - Invariants after any move: positions are unique among the team's non-archived tasks; the
 *   relative order of every OTHER task of the team is unchanged (hidden tasks -- Done, in an active
 *   sprint -- are never reordered involuntarily); the tasks of other teams (and archived tasks) keep
 *   their positions. Each call flushes.
 * - Any developer may reorder (membership not required).
 * - Refusals (nothing changed, \DomainException subclasses in App\Domain\Task\Exception):
 *   - TaskLockedInActiveSprintException: the moved task is in an active sprint (a reference task in
 *     an active sprint is a valid anchor; a task whose sprints are all closed may move);
 *   - TaskAlreadyArchivedException: the moved task is archived;
 *   - InvalidBacklogReferenceException (HTTP 422): the reference belongs to another team, is
 *     archived, or is the moved task itself.
 * - Concurrency: one explicit transaction locks the team row (lock order: team rows first) and
 *   computes positions from the database state under that lock (not from possibly stale entities).
 *
 * Fetched with static::getContainer()->get(...): the service must stay available in the test
 * container (used by a controller, or a public `test.` alias).
 */
final class BacklogReorderingTest extends KernelTestCase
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

    // ---------------------------------------------------------------- top / bottom

    public function testMoveToTopPlacesTheTaskBeforeTheMinimum(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b, $c, $d] = $this->persistTasks($core, [0, 10, 20, 30]);

        $this->reordering->moveToTop($c, $this->alice);

        self::assertSame([-1, 0, 10, 30], $this->storedPositions([$c, $a, $b, $d]));
        self::assertSame($this->ids([$c, $a, $b, $d]), $this->backlogOrder($core));
    }

    public function testMoveToTopOfTheFirstTaskChangesNothing(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b, $c] = $this->persistTasks($core, [-5, 10, 20]);

        $this->reordering->moveToTop($a, $this->alice);

        self::assertSame([-5, 10, 20], $this->storedPositions([$a, $b, $c]));
    }

    public function testMoveToTopIgnoresArchivedTasks(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b] = $this->persistTasks($core, [0, 10]);
        $archived = $this->persistTask($core, -100, archived: true);

        $this->reordering->moveToTop($b, $this->alice);

        self::assertSame([-1, 0, -100], $this->storedPositions([$b, $a, $archived]));
    }

    public function testMoveToBottomPlacesTheTaskAfterTheMaximum(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b, $c, $d] = $this->persistTasks($core, [0, 10, 20, 30]);

        $this->reordering->moveToBottom($b, $this->alice);

        self::assertSame([0, 20, 30, 31], $this->storedPositions([$a, $c, $d, $b]));
        self::assertSame($this->ids([$a, $c, $d, $b]), $this->backlogOrder($core));
    }

    public function testMoveToBottomOfTheLastTaskChangesNothing(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b, $c] = $this->persistTasks($core, [0, 10, 20]);

        $this->reordering->moveToBottom($c, $this->alice);

        self::assertSame([0, 10, 20], $this->storedPositions([$a, $b, $c]));
    }

    public function testMoveToBottomIgnoresArchivedTasks(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b] = $this->persistTasks($core, [0, 10]);
        $archived = $this->persistTask($core, 100, archived: true);

        $this->reordering->moveToBottom($a, $this->alice);

        self::assertSame([10, 11, 100], $this->storedPositions([$b, $a, $archived]));
    }

    // ---------------------------------------------------------------- before / after

    public function testMoveBeforePlacesTheTaskImmediatelyBeforeTheReference(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b, $c, $d, $e] = $this->persistTasks($core, [0, 10, 20, 30, 40]);

        $this->reordering->moveBefore($e, $b, $this->alice);

        self::assertSame($this->ids([$a, $e, $b, $c, $d]), $this->backlogOrder($core));
        $this->assertUniquePositions($core);
    }

    public function testMoveAfterPlacesTheTaskImmediatelyAfterTheReference(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b, $c, $d, $e] = $this->persistTasks($core, [0, 10, 20, 30, 40]);

        $this->reordering->moveAfter($a, $c, $this->alice);

        self::assertSame($this->ids([$b, $c, $a, $d, $e]), $this->backlogOrder($core));
        $this->assertUniquePositions($core);
    }

    public function testMoveBeforeWorksWithoutGapsBetweenPositions(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b, $c, $d] = $this->persistTasks($core, [0, 1, 2, 3]);

        $this->reordering->moveBefore($d, $b, $this->alice);

        self::assertSame($this->ids([$a, $d, $b, $c]), $this->backlogOrder($core));
        $this->assertUniquePositions($core);
    }

    public function testMoveAfterWorksWithoutGapsBetweenPositions(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b, $c, $d] = $this->persistTasks($core, [0, 1, 2, 3]);

        $this->reordering->moveAfter($a, $c, $this->alice);

        self::assertSame($this->ids([$b, $c, $a, $d]), $this->backlogOrder($core));
        $this->assertUniquePositions($core);
    }

    public function testMoveBeforeTheFirstAndAfterTheLastTask(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b, $c] = $this->persistTasks($core, [0, 1, 2]);

        $this->reordering->moveBefore($c, $a, $this->alice);
        self::assertSame($this->ids([$c, $a, $b]), $this->backlogOrder($core));

        $this->reordering->moveAfter($c, $b, $this->alice);
        self::assertSame($this->ids([$a, $b, $c]), $this->backlogOrder($core));
        $this->assertUniquePositions($core);
    }

    public function testArchivedTasksAreIgnoredAndKeepTheirPosition(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b, $c] = $this->persistTasks($core, [0, 1, 2]);
        // Archived task at the position right before b: it must not get in the way.
        $archived = $this->persistTask($core, 1, archived: true);

        $this->reordering->moveBefore($c, $b, $this->alice);

        self::assertSame($this->ids([$a, $c, $b]), $this->backlogOrder($core));
        $this->assertUniquePositions($core);
        self::assertSame([1], $this->storedPositions([$archived]));
    }

    // ---------------------------------------------------------------- hidden tasks

    public function testHiddenTasksKeepTheirRelativeOrder(): void
    {
        $core = $this->persistTeam('Core');
        $v1 = $this->persistTask($core, 0);
        $h1 = $this->persistTask($core, 1, done: true);
        $v2 = $this->persistTask($core, 2);
        $h2 = $this->persistTask($core, 3);
        $v3 = $this->persistTask($core, 4);
        $h3 = $this->persistTask($core, 5, done: true);
        $v4 = $this->persistTask($core, 6);
        $h4 = $this->persistTask($core, 7);
        $this->putInActiveSprint($core, [$h2, $h4]);

        // A filtered view shows v1 v2 v3 v4; v4 is dropped between v1 and v2.
        $this->reordering->moveBefore($v4, $v2, $this->alice);
        self::assertSame($this->ids([$v1, $h1, $v4, $v2, $h2, $v3, $h3, $h4]), $this->backlogOrder($core));
        $this->assertUniquePositions($core);

        // v1 is dropped after v3.
        $this->reordering->moveAfter($v1, $v3, $this->alice);
        self::assertSame($this->ids([$h1, $v4, $v2, $h2, $v3, $v1, $h3, $h4]), $this->backlogOrder($core));
        $this->assertUniquePositions($core);

        $this->reordering->moveToTop($v3, $this->alice);
        self::assertSame($this->ids([$v3, $h1, $v4, $v2, $h2, $v1, $h3, $h4]), $this->backlogOrder($core));

        $this->reordering->moveToBottom($v4, $this->alice);
        self::assertSame($this->ids([$v3, $h1, $v2, $h2, $v1, $h3, $h4, $v4]), $this->backlogOrder($core));
        $this->assertUniquePositions($core);
    }

    public function testASequenceOfMovesKeepsPositionsUniqueAndOtherTasksInOrder(): void
    {
        $core = $this->persistTeam('Core');
        $tasks = $this->persistTasks($core, [0, 1, 2, 3, 4, 5, 6, 7]);
        $expected = $this->ids($tasks);
        $moves = [
            ['before', 7, 0], ['after', 0, 7], ['before', 3, 4], ['after', 5, 2],
            ['top', 6, null], ['bottom', 1, null], ['before', 2, 6], ['after', 4, 1],
            ['before', 0, 3], ['after', 7, 0], ['top', 1, null], ['bottom', 6, null],
        ];

        foreach ($moves as [$kind, $taskIndex, $referenceIndex]) {
            $task = $tasks[$taskIndex];
            $reference = null === $referenceIndex ? null : $tasks[$referenceIndex];
            $this->applyMove($kind, $task, $reference);
            $expected = self::expectedOrder($expected, $kind, (int) $task->getId(), $reference?->getId());

            self::assertSame($expected, $this->backlogOrder($core), \sprintf('after %s of task #%d', $kind, $taskIndex));
            $this->assertUniquePositions($core);
        }
    }

    public function testADoneTaskInTheBacklogCanBeMoved(): void
    {
        $core = $this->persistTeam('Core');
        $a = $this->persistTask($core, 0);
        $b = $this->persistTask($core, 10);
        $done = $this->persistTask($core, 20, done: true);

        $this->reordering->moveToTop($done, $this->alice);
        self::assertSame($this->ids([$done, $a, $b]), $this->backlogOrder($core));

        $this->reordering->moveAfter($done, $a, $this->alice);
        self::assertSame($this->ids([$a, $done, $b]), $this->backlogOrder($core));
    }

    // ---------------------------------------------------------------- TASK 116: Done tasks keep their position

    /**
     * TASK 116, DoD example: A, B(Done), C; A goes to the end (bottom, or after C). B keeps its
     * stored position, the global order is B, C, A.
     *
     * @return iterable<string, array{string}>
     */
    public static function toTheEndMoves(): iterable
    {
        yield 'bottom' => ['bottom'];
        yield 'after the last task' => ['after'];
    }

    #[DataProvider('toTheEndMoves')]
    public function testMovingATaskToTheEndKeepsThePositionOfAHiddenDoneTask(string $kind): void
    {
        $core = $this->persistTeam('Core');
        $a = $this->persistTask($core, 0);
        $b = $this->persistTask($core, 1, done: true);
        $c = $this->persistTask($core, 2);

        $this->applyMove($kind, $a, 'after' === $kind ? $c : null);

        self::assertSame($this->ids([$b, $c, $a]), $this->backlogOrder($core));
        self::assertSame([1, 2], $this->storedPositions([$b, $c]));
        $this->assertUniquePositions($core);
    }

    /**
     * No free integer right after the reference, a Done task just behind it: the room must be made
     * on the other side (or by any means) without rewriting the Done task.
     */
    public function testMoveAfterATaskFollowedByADoneTaskKeepsTheDoneTaskPosition(): void
    {
        $core = $this->persistTeam('Core');
        $a = $this->persistTask($core, 0);
        $b = $this->persistTask($core, 1, done: true);
        $c = $this->persistTask($core, 2);
        $d = $this->persistTask($core, 3);

        $this->reordering->moveAfter($d, $a, $this->alice);

        self::assertSame($this->ids([$a, $d, $b, $c]), $this->backlogOrder($core));
        self::assertSame([1], $this->storedPositions([$b]));
        $this->assertUniquePositions($core);
    }

    public function testMoveBeforeADoneTaskKeepsItsPosition(): void
    {
        $core = $this->persistTeam('Core');
        $a = $this->persistTask($core, 0);
        $b = $this->persistTask($core, 1, done: true);
        $c = $this->persistTask($core, 2);
        $d = $this->persistTask($core, 3);

        $this->reordering->moveBefore($d, $b, $this->alice);

        self::assertSame($this->ids([$a, $d, $b, $c]), $this->backlogOrder($core));
        self::assertSame([1], $this->storedPositions([$b]));
        $this->assertUniquePositions($core);
    }

    public function testMoveAfterAVisibleTaskFollowedByADoneTaskKeepsTheDoneTaskPosition(): void
    {
        $core = $this->persistTeam('Core');
        $a = $this->persistTask($core, 0);
        $b = $this->persistTask($core, 1);
        $c = $this->persistTask($core, 2, done: true);
        $d = $this->persistTask($core, 3);

        $this->reordering->moveAfter($a, $b, $this->alice);

        self::assertSame($this->ids([$b, $a, $c, $d]), $this->backlogOrder($core));
        self::assertSame([2], $this->storedPositions([$c]));
        $this->assertUniquePositions($core);
    }

    public function testMoveBeforeAVisibleTaskPrecededByADoneTaskKeepsTheDoneTaskPosition(): void
    {
        $core = $this->persistTeam('Core');
        $a = $this->persistTask($core, 0);
        $b = $this->persistTask($core, 1, done: true);
        $c = $this->persistTask($core, 2);
        $d = $this->persistTask($core, 3);

        $this->reordering->moveBefore($a, $c, $this->alice);

        self::assertSame($this->ids([$b, $a, $c, $d]), $this->backlogOrder($core));
        self::assertSame([1], $this->storedPositions([$b]));
        $this->assertUniquePositions($core);
    }

    /** Several Done tasks scattered in a packed backlog: none of them is rewritten by the moves. */
    public function testASequenceOfMovesKeepsThePositionsOfDoneTasksWhenTheyCanBeAvoided(): void
    {
        $core = $this->persistTeam('Core');
        $v1 = $this->persistTask($core, 0);
        $d1 = $this->persistTask($core, 1, done: true);
        $v2 = $this->persistTask($core, 2);
        $v3 = $this->persistTask($core, 3);
        $d2 = $this->persistTask($core, 4, done: true);
        $v4 = $this->persistTask($core, 5);
        $v5 = $this->persistTask($core, 6);

        $this->reordering->moveAfter($v5, $v1, $this->alice);
        self::assertSame($this->ids([$v1, $v5, $d1, $v2, $v3, $d2, $v4]), $this->backlogOrder($core));

        $this->reordering->moveBefore($v1, $v4, $this->alice);
        self::assertSame($this->ids([$v5, $d1, $v2, $v3, $d2, $v1, $v4]), $this->backlogOrder($core));

        $this->reordering->moveAfter($v4, $v5, $this->alice);
        self::assertSame($this->ids([$v5, $v4, $d1, $v2, $v3, $d2, $v1]), $this->backlogOrder($core));

        $this->reordering->moveToTop($v3, $this->alice);
        $this->reordering->moveToBottom($v5, $this->alice);
        self::assertSame($this->ids([$v3, $v4, $d1, $v2, $d2, $v1, $v5]), $this->backlogOrder($core));

        self::assertSame([1, 4], $this->storedPositions([$d1, $d2]));
        $this->assertUniquePositions($core);
    }

    public function testOtherTeamsAreUntouched(): void
    {
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        [$a, $b, $c] = $this->persistTasks($core, [0, 1, 2]);
        $platformTasks = $this->persistTasks($platform, [-3, 0, 1, 2, 3]);

        $this->reordering->moveToTop($c, $this->alice);
        $this->reordering->moveBefore($a, $b, $this->alice);
        $this->reordering->moveAfter($c, $b, $this->alice);
        $this->reordering->moveToBottom($b, $this->alice);

        self::assertSame([-3, 0, 1, 2, 3], $this->storedPositions($platformTasks));
    }

    public function testAnyDeveloperMayReorder(): void
    {
        $bob = $this->register('bob@example.com', 'Bob');
        $core = $this->persistTeam('Core');
        $core->addMember($this->alice);
        $this->entityManager->flush();
        [$a, $b] = $this->persistTasks($core, [0, 1]);

        // Bob is not a member of the team.
        $this->reordering->moveToTop($b, $bob);

        self::assertSame($this->ids([$b, $a]), $this->backlogOrder($core));
    }

    // ---------------------------------------------------------------- sprints

    /**
     * @return iterable<string, array{string}>
     */
    public static function moveKinds(): iterable
    {
        yield 'top' => ['top'];
        yield 'bottom' => ['bottom'];
        yield 'before' => ['before'];
        yield 'after' => ['after'];
    }

    #[DataProvider('moveKinds')]
    public function testATaskInAnActiveSprintCannotBeMoved(string $kind): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b, $c] = $this->persistTasks($core, [0, 10, 20]);
        $this->putInActiveSprint($core, [$b]);
        $reference = 'before' === $kind ? $a : $c;

        $this->assertRefused(TaskLockedInActiveSprintException::class, $kind, $b, $reference, [$a, $b, $c], [0, 10, 20]);
    }

    public function testATaskInAnActiveSprintIsAValidReference(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b, $c] = $this->persistTasks($core, [0, 1, 2]);
        $this->putInActiveSprint($core, [$b]);

        $this->reordering->moveBefore($c, $b, $this->alice);
        self::assertSame($this->ids([$a, $c, $b]), $this->backlogOrder($core));

        $this->reordering->moveAfter($a, $b, $this->alice);
        self::assertSame($this->ids([$c, $b, $a]), $this->backlogOrder($core));
        $this->assertUniquePositions($core);
    }

    public function testATaskWhoseSprintsAreClosedCanBeMoved(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b] = $this->persistTasks($core, [0, 10]);
        $sprint = $this->putInActiveSprint($core, [$b]);
        $sprint->close();
        $this->entityManager->flush();

        $this->reordering->moveToTop($b, $this->alice);

        self::assertSame($this->ids([$b, $a]), $this->backlogOrder($core));
    }

    // ---------------------------------------------------------------- refusals

    #[DataProvider('moveKinds')]
    public function testAnArchivedTaskCannotBeMoved(string $kind): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b] = $this->persistTasks($core, [0, 10]);
        $archived = $this->persistTask($core, 5, archived: true);

        $this->assertRefused(TaskAlreadyArchivedException::class, $kind, $archived, $a, [$a, $b, $archived], [0, 10, 5]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidReferences(): iterable
    {
        foreach (['before', 'after'] as $kind) {
            yield $kind.', other team' => [$kind, 'otherTeam'];
            yield $kind.', archived' => [$kind, 'archived'];
            yield $kind.', itself' => [$kind, 'itself'];
        }
    }

    #[DataProvider('invalidReferences')]
    public function testAnInvalidReferenceIsRefused(string $kind, string $case): void
    {
        $core = $this->persistTeam('Core');
        $platform = $this->persistTeam('Platform');
        [$a, $b, $c] = $this->persistTasks($core, [0, 10, 20]);
        $otherTeam = $this->persistTask($platform, 5);
        $archived = $this->persistTask($core, 15, archived: true);
        $reference = match ($case) {
            'otherTeam' => $otherTeam,
            'archived' => $archived,
            'itself' => $c,
        };

        $this->assertRefused(InvalidBacklogReferenceException::class, $kind, $c, $reference, [$a, $b, $c, $otherTeam, $archived], [0, 10, 20, 5, 15]);
    }

    // ---------------------------------------------------------------- stale state

    public function testMoveToTopUsesTheCurrentPositionsNotStaleEntities(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b, $c] = $this->persistTasks($core, [0, 1, 2]);
        // Another client moved c to the top meanwhile: the managed entity still says 2.
        $this->connection->executeStatement('UPDATE task SET backlog_position = -1 WHERE id = ?', [$c->getId()]);
        self::assertSame(2, $c->getBacklogPosition());

        $this->reordering->moveToTop($b, $this->alice);

        self::assertSame($this->ids([$b, $c, $a]), $this->backlogOrder($core));
        $this->assertUniquePositions($core);
    }

    public function testMoveBeforeUsesTheCurrentPositionOfAStaleReference(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b, $c] = $this->persistTasks($core, [0, 10, 20]);
        // Another client moved c to the top meanwhile: the managed entity still says 20.
        $this->connection->executeStatement('UPDATE task SET backlog_position = -5 WHERE id = ?', [$c->getId()]);
        self::assertSame(20, $c->getBacklogPosition());

        $this->reordering->moveBefore($b, $c, $this->alice);

        self::assertSame($this->ids([$b, $c, $a]), $this->backlogOrder($core));
        $this->assertUniquePositions($core);
    }

    public function testAMoveFromAStaleEntityComputesFromTheDatabaseState(): void
    {
        $core = $this->persistTeam('Core');
        [$a, $b, $c, $d] = $this->persistTasks($core, [0, 1, 2, 3]);

        // d goes to the top (database minimum becomes -1); the in-memory c still says 2.
        $this->reordering->moveToTop($d, $this->alice);
        self::assertSame(2, $c->getBacklogPosition());

        // Computing from the stale minimum would give c the position -1, colliding with d.
        $this->reordering->moveToTop($c, $this->alice);

        self::assertSame($this->ids([$c, $d, $a, $b]), $this->backlogOrder($core));
        self::assertSame([-2, -1, 0, 1], $this->storedPositions([$c, $d, $a, $b]));
        $this->assertUniquePositions($core);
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

    /**
     * @param class-string<\DomainException> $exceptionClass
     * @param list<Task>                     $watched
     * @param list<int>                      $expectedPositions
     */
    private function assertRefused(string $exceptionClass, string $kind, Task $task, Task $reference, array $watched, array $expectedPositions): void
    {
        try {
            $this->applyMove($kind, $task, $reference);
            self::fail(\sprintf('%s expected.', $exceptionClass));
        } catch (\DomainException $exception) {
            self::assertInstanceOf($exceptionClass, $exception);
        }

        self::assertSame($expectedPositions, $this->storedPositions($watched));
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
     * Ids of the team's non-archived tasks in backlog order.
     *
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
        $association = new TeamTaskType($team, $this->type);
        $this->entityManager->persist($association);
        $this->entityManager->flush();

        return $team;
    }

    /** Type names get a random suffix so that they never collide with seeded or other types. */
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

    /** Each task gets its own project (unique random name). */
    private function persistTask(Team $team, int $position, bool $archived = false, bool $done = false): Task
    {
        $project = new Project('Project '.bin2hex(random_bytes(6)));
        $task = new Task('Task at '.$position, $project, $team, $this->type, $this->alice);
        $task->setBacklogPosition($position);
        if ($archived) {
            $task->archive();
        }
        $this->entityManager->persist($project);
        $this->entityManager->persist($task);
        $this->entityManager->flush();
        if ($done) {
            $this->connection->executeStatement("UPDATE task SET status = 'done' WHERE id = ?", [$task->getId()]);
            $this->entityManager->refresh($task);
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
        $this->entityManager->persist($sprint);
        foreach ($tasks as $task) {
            $this->entityManager->persist(SprintOccurrence::planned($sprint, $task, null));
        }
        $this->entityManager->flush();

        return $sprint;
    }
}
