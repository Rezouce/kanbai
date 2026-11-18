<?php

namespace App\Service\Task;

use App\Domain\Task\Exception\BacklogMoveImpossibleException;
use App\Domain\Task\Exception\ConcurrentTaskTeamChangeException;
use App\Domain\Task\Exception\InvalidBacklogReferenceException;
use App\Domain\Task\Exception\TaskAlreadyArchivedException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Entity\Developer;
use App\Entity\Task;
use App\Entity\Team;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\TaskRepository;
use App\Repository\TeamRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Backlog reordering use case (TASK 036, API and, later, MCP).
 *
 * - The backlog of a team is its NON-ARCHIVED tasks, every status and tasks in an active sprint
 *   included, ordered by backlogPosition ASC then id.
 * - moveToTop / moveToBottom: position = minimum - 1 / maximum + 1 of the team's non-archived
 *   tasks; a task already first / last is unchanged. No other position changes.
 * - moveBefore / moveAfter: the task is placed immediately before / after the reference. The
 *   other tasks keep their relative order. The backlogPosition of a task in an active sprint is
 *   never rewritten (TASK 093): the moved task takes the free integer between its new
 *   neighbours, else only the tasks outside an active sprint shift to make room; if impossible,
 *   BacklogMoveImpossibleException (409). TASK 116: Done tasks (hidden by default) are protected
 *   too as far as possible: shifting is tried forward then backward without touching them or
 *   active-sprint tasks; only if both fail may Done tasks shift (last resort, order preserved).
 * - Refusals, nothing changed: TaskAlreadyArchivedException (moved task archived),
 *   TaskLockedInActiveSprintException (moved task in an active sprint; a reference in an active
 *   sprint is a valid anchor), InvalidBacklogReferenceException (reference of another team,
 *   archived, or the moved task itself). Any developer may reorder.
 *
 * Concurrency: one explicit transaction locks the team row (TeamRepository::lockByIds()), then
 * the task row (TaskRepository::lockById(), PESSIMISTIC_WRITE; the task deleted meanwhile gives
 * TaskNotFoundException, 404). Positions and the reference are read from the
 * database under that lock, never from possibly stale entities. If the task changed team in
 * between, the transaction is rolled back and retried with its new team. Every call flushes.
 */
final class BacklogReordering
{
    private const int MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TeamRepository $teams,
        private readonly SprintOccurrenceRepository $occurrences,
        private readonly TaskRepository $tasks,
    ) {
    }

    /**
     * @throws TaskAlreadyArchivedException|TaskLockedInActiveSprintException
     * @throws ConcurrentTaskTeamChangeException the task kept changing team concurrently (after the retries)
     */
    public function moveToTop(Task $task, Developer $actor): void
    {
        $this->run($task, static fn (array $backlog, int $taskId): array => self::top($backlog, $taskId));
    }

    /**
     * @throws TaskAlreadyArchivedException|TaskLockedInActiveSprintException
     * @throws ConcurrentTaskTeamChangeException the task kept changing team concurrently (after the retries)
     */
    public function moveToBottom(Task $task, Developer $actor): void
    {
        $this->run($task, static fn (array $backlog, int $taskId): array => self::bottom($backlog, $taskId));
    }

    /**
     * @throws TaskAlreadyArchivedException|TaskLockedInActiveSprintException
     * @throws InvalidBacklogReferenceException
     * @throws ConcurrentTaskTeamChangeException the task kept changing team concurrently (after the retries)
     */
    public function moveBefore(Task $task, Task $reference, Developer $actor): void
    {
        $this->run($task, fn (array $backlog, int $taskId, int $teamId): array => $this->relative($backlog, $taskId, $teamId, $reference, true));
    }

    /**
     * @throws TaskAlreadyArchivedException|TaskLockedInActiveSprintException
     * @throws InvalidBacklogReferenceException
     * @throws ConcurrentTaskTeamChangeException the task kept changing team concurrently (after the retries)
     */
    public function moveAfter(Task $task, Task $reference, Developer $actor): void
    {
        $this->run($task, fn (array $backlog, int $taskId, int $teamId): array => $this->relative($backlog, $taskId, $teamId, $reference, false));
    }

    /**
     * The team backlog as the API lists it: the team's non-archived tasks ordered by position.
     *
     * @return list<array{id: int, backlogPosition: int}>
     */
    public function positions(Team $team): array
    {
        return array_map(
            static fn (array $entry): array => ['id' => $entry['id'], 'backlogPosition' => $entry['position']],
            $this->backlog((int) $team->getId()),
        );
    }

    /**
     * @param \Closure(list<array{id: int, position: int}>, int, int): list<array{id: int, position: int}> $plan
     *                                                    receives the locked backlog, the moved task id and the team id; returns the target positions
     */
    private function run(Task $task, \Closure $plan): void
    {
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; ++$attempt) {
            if ($this->attempt($task, $plan)) {
                return;
            }
        }

        throw ConcurrentTaskTeamChangeException::forTask($task->getTitle());
    }

    /** @return bool false when the task changed team concurrently (rolled back, to be retried) */
    private function attempt(Task $task, \Closure $plan): bool
    {
        $connection = $this->entityManager->getConnection();
        $taskId = (int) $task->getId();
        $teamId = $connection->fetchOne('SELECT team_id FROM task WHERE id = ?', [$taskId]);
        if (false === $teamId) {
            throw TaskNotFoundException::forId($taskId);
        }
        $teamId = (int) $teamId;

        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the
        // EntityManager on any exception, refusals included.
        $connection->beginTransaction();

        try {
            $this->teams->lockByIds([$teamId]);
            $this->tasks->lockById($taskId);

            if ((int) $task->getTeam()->getId() !== $teamId) {
                $connection->rollBack();

                return false;
            }
            if ($task->isArchived()) {
                throw TaskAlreadyArchivedException::forTask($task->getTitle());
            }
            if ($this->occurrences->isInActiveSprint($task)) {
                throw TaskLockedInActiveSprintException::forTask($task->getTitle());
            }

            $backlog = $this->backlog($teamId);
            $this->store($backlog, $plan($backlog, $taskId, $teamId));

            $this->entityManager->refresh($task);
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        return true;
    }

    /**
     * @return list<array{id: int, position: int}> the team's non-archived tasks, backlog order
     */
    private function backlog(int $teamId): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, backlog_position FROM task WHERE team_id = ? AND archived_at IS NULL ORDER BY backlog_position ASC, id ASC',
            [$teamId],
        );

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'position' => (int) $row['backlog_position']],
            $rows,
        );
    }

    /**
     * @param list<array{id: int, position: int}> $backlog
     *
     * @return list<array{id: int, position: int}>
     */
    private static function top(array $backlog, int $taskId): array
    {
        $first = $backlog[0];
        if ($first['id'] === $taskId) {
            return $backlog;
        }

        return self::withPosition($backlog, $taskId, $first['position'] - 1);
    }

    /**
     * @param list<array{id: int, position: int}> $backlog
     *
     * @return list<array{id: int, position: int}>
     */
    private static function bottom(array $backlog, int $taskId): array
    {
        $last = $backlog[\count($backlog) - 1];
        if ($last['id'] === $taskId) {
            return $backlog;
        }

        return self::withPosition($backlog, $taskId, $last['position'] + 1);
    }

    /**
     * @param list<array{id: int, position: int}> $backlog
     *
     * @return list<array{id: int, position: int}>
     */
    private static function withPosition(array $backlog, int $taskId, int $position): array
    {
        return array_map(
            static fn (array $entry): array => $entry['id'] === $taskId ? ['id' => $taskId, 'position' => $position] : $entry,
            $backlog,
        );
    }

    /**
     * Places the moved task just before / after the reference without changing the relative order
     * of the other tasks. A task in an active sprint is never rewritten: the moved task takes the
     * free integer between its new neighbours, else only the tasks outside an active sprint shift
     * to make room (BacklogMoveImpossibleException if that is not possible).
     *
     * @param list<array{id: int, position: int}> $backlog
     *
     * @return list<array{id: int, position: int}>
     */
    private function relative(array $backlog, int $taskId, int $teamId, Task $reference, bool $before): array
    {
        $referenceId = (int) $reference->getId();
        if ($referenceId === $taskId) {
            throw InvalidBacklogReferenceException::itself();
        }

        $referenceRow = $this->connection()->fetchAssociative(
            'SELECT team_id, archived_at FROM task WHERE id = ?',
            [$referenceId],
        );
        // Read under the team lock: the reference cannot leave or join the team meanwhile.
        if (false === $referenceRow || (int) $referenceRow['team_id'] !== $teamId) {
            throw InvalidBacklogReferenceException::otherTeam();
        }
        if (null !== $referenceRow['archived_at']) {
            throw InvalidBacklogReferenceException::archived();
        }

        $moved = null;
        $order = [];
        foreach ($backlog as $entry) {
            if ($entry['id'] === $taskId) {
                $moved = $entry;
            } else {
                $order[] = $entry;
            }
        }
        $index = null;
        foreach ($order as $offset => $entry) {
            if ($entry['id'] === $referenceId) {
                $index = $offset;
            }
        }
        if (null === $moved || null === $index) {
            throw new \LogicException(\sprintf('Task %d is not in the backlog of team %d.', $taskId, $teamId));
        }

        $at = $before ? $index : $index + 1;
        $sprintIds = $this->activeSprintIds($teamId);
        $placed = null;
        // First choice: neither active-sprint tasks nor Done tasks (hidden by default) are
        // rewritten. Last resort, only if no such placement exists: Done tasks may shift.
        foreach ([$sprintIds + $this->doneIds($teamId), $sprintIds] as $frozen) {
            $placed = self::placeForward($order, $at, $frozen) ?? self::placeBackward($order, $at, $frozen);
            if (null !== $placed) {
                break;
            }
        }
        if (null === $placed) {
            throw BacklogMoveImpossibleException::betweenActiveSprintTasks();
        }
        [$position, $shifts] = $placed;

        $target = [];
        foreach ($backlog as $entry) {
            $target[] = $entry['id'] === $taskId
                ? ['id' => $taskId, 'position' => $position]
                : ['id' => $entry['id'], 'position' => $shifts[$entry['id']] ?? $entry['position']];
        }

        return $target;
    }

    /**
     * Puts the moved task right after its previous neighbour, pushing the following tasks up by
     * one as needed. Null when a task in an active sprint would have to move.
     *
     * @param list<array{id: int, position: int}> $order  the other tasks, backlog order
     * @param array<int, true>                    $frozen
     *
     * @return array{int, array<int, int>}|null the moved position and the new positions of shifted tasks
     */
    private static function placeForward(array $order, int $at, array $frozen): ?array
    {
        if (0 === $at) {
            return [$order[0]['position'] - 1, []];
        }
        $position = $order[$at - 1]['position'] + 1;
        $shifts = [];
        $current = $position;
        for ($i = $at, $count = \count($order); $i < $count && $order[$i]['position'] <= $current; ++$i) {
            if (isset($frozen[$order[$i]['id']])) {
                return null;
            }
            $shifts[$order[$i]['id']] = ++$current;
        }

        return [$position, $shifts];
    }

    /**
     * Mirror of placeForward(): right before the next neighbour, pushing the previous tasks down.
     *
     * @param list<array{id: int, position: int}> $order
     * @param array<int, true>                    $frozen
     *
     * @return array{int, array<int, int>}|null
     */
    private static function placeBackward(array $order, int $at, array $frozen): ?array
    {
        if ($at >= \count($order)) {
            return [$order[\count($order) - 1]['position'] + 1, []];
        }
        $position = $order[$at]['position'] - 1;
        $shifts = [];
        $current = $position;
        for ($i = $at - 1; $i >= 0 && $order[$i]['position'] >= $current; --$i) {
            if (isset($frozen[$order[$i]['id']])) {
                return null;
            }
            $shifts[$order[$i]['id']] = --$current;
        }

        return [$position, $shifts];
    }

    /**
     * @return array<int, true> ids of the team's tasks taking part in a sprint not closed
     */
    private function activeSprintIds(int $teamId): array
    {
        $ids = $this->connection()->fetchFirstColumn(
            'SELECT DISTINCT o.task_id FROM sprint_occurrence o INNER JOIN sprint s ON s.id = o.sprint_id INNER JOIN task t ON t.id = o.task_id WHERE t.team_id = ? AND s.ended_at IS NULL',
            [$teamId],
        );

        return array_fill_keys(array_map('intval', $ids), true);
    }

    /**
     * @return array<int, true> ids of the team's non-archived Done tasks
     */
    private function doneIds(int $teamId): array
    {
        $ids = $this->connection()->fetchFirstColumn(
            "SELECT id FROM task WHERE team_id = ? AND archived_at IS NULL AND status = 'done'",
            [$teamId],
        );

        return array_fill_keys(array_map('intval', $ids), true);
    }

    /**
     * @param list<array{id: int, position: int}> $current
     * @param list<array{id: int, position: int}> $target
     */
    private function store(array $current, array $target): void
    {
        $connection = $this->connection();
        $previous = [];
        foreach ($current as $entry) {
            $previous[$entry['id']] = $entry['position'];
        }

        foreach ($target as $entry) {
            if ($previous[$entry['id']] !== $entry['position']) {
                $connection->executeStatement('UPDATE task SET backlog_position = ? WHERE id = ?', [$entry['position'], $entry['id']]);
            }
        }
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        return $this->entityManager->getConnection();
    }
}
