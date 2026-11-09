<?php

namespace App\Service\Task;

use App\Domain\Task\Exception\BlockedTaskStatusChangeException;
use App\Domain\Task\Exception\InvalidStatusTransitionException;
use App\Domain\Task\Exception\ReopeningOutsideActiveSprintException;
use App\Domain\Task\Exception\StatusTransitionOutsideActiveSprintException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Task;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\TaskRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Task status transition use case (TASK 040, API and, later, MCP). Any developer may move any task.
 *
 * Allowed transitions: To do -> In progress, In progress -> To do, In progress -> Done, and, only
 * while the task takes part in an active sprint, Done -> In progress and Done -> To do. Checked in
 * this order, a refusal changes nothing:
 * 1. the task is blocked: BlockedTaskStatusChangeException (any status change);
 * 2. the pair (current, target) is not allowed, a status to itself included:
 *    InvalidStatusTransitionException;
 * 3. Done -> any status while the task is not in an active sprint (closed sprint or none):
 *    ReopeningOutsideActiveSprintException;
 * 4. any other status change while the task is not in an active sprint (TASK 119, backlog or
 *    closed sprints only): StatusTransitionOutsideActiveSprintException.
 *
 * Auto-assignment: To do -> In progress on a task without assignee assigns the actor (through
 * TaskAssignments::assignSelf(), appended last). No other transition assigns anybody.
 * Blocking, approvals and sprint membership are not changed.
 *
 * Concurrency (lock order: team row, then task row): one explicit transaction locks the task's
 * team row (FOR UPDATE, serialized with the sprint use cases), then the task row (refresh FOR
 * UPDATE, reloading status, blocking and assignees), so the checks are taken on committed data.
 * Every refusal rolls back before anything is modified.
 */
final class TaskStatusTransition
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SprintOccurrenceRepository $occurrences,
        private readonly TaskRepository $tasks,
        private readonly TaskAssignments $assignments,
    ) {
    }

    /**
     * @throws TaskNotFoundException                 the task was deleted since the caller read it
     * @throws BlockedTaskStatusChangeException      the task is blocked
     * @throws InvalidStatusTransitionException      the transition is not allowed
     * @throws ReopeningOutsideActiveSprintException a Done task outside an active sprint is reopened
     * @throws StatusTransitionOutsideActiveSprintException the task is not Done and not in an active sprint
     *
     * @param (callable(Task): void)|null $guard extra check run under the locks, on the reloaded
     *                                           task, after the standard checks and before any
     *                                           write; it refuses by throwing (used by the MCP)
     */
    public function transition(Task $task, TaskStatus $target, Developer $actor, ?callable $guard = null): void
    {
        $connection = $this->entityManager->getConnection();
        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the
        // EntityManager on any exception, refusals included.
        $connection->beginTransaction();

        try {
            $this->entityManager->lock($task->getTeam(), LockMode::PESSIMISTIC_WRITE);
            $this->tasks->lockById($task->getId());

            $current = $task->getStatus();
            if ($task->isBlocked()) {
                throw BlockedTaskStatusChangeException::forTask($task->getTitle());
            }
            if (!self::isAllowed($current, $target)) {
                throw InvalidStatusTransitionException::between($task->getTitle(), $current, $target);
            }
            if (TaskStatus::Done === $current && !$this->occurrences->isInActiveSprint($task)) {
                throw ReopeningOutsideActiveSprintException::forTask($task->getTitle());
            }
            if (!$this->occurrences->isInActiveSprint($task)) {
                throw StatusTransitionOutsideActiveSprintException::forTask($task->getTitle());
            }

            if (null !== $guard) {
                $guard($task);
            }

            // Runs before the status is flushed: TaskAssignments reloads the task (discarding
            // unflushed changes) and refuses an inactive actor before any write.
            if (TaskStatus::ToDo === $current && TaskStatus::InProgress === $target && [] === $task->getAssignees()) {
                $this->assignments->assignSelf($task, $actor);
            }

            $task->moveToStatus($target);
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $exception;
        }
    }

    /**
     * Statuses a task in $from may move to (before the blocking and the Done reopening checks).
     * Outside an active sprint (TASK 119) a task cannot change status: no target.
     *
     * @return list<TaskStatus>
     */
    public static function targetsFrom(TaskStatus $from, bool $inActiveSprint = true): array
    {
        if (!$inActiveSprint) {
            return [];
        }

        return match ($from) {
            TaskStatus::ToDo => [TaskStatus::InProgress],
            TaskStatus::InProgress => [TaskStatus::ToDo, TaskStatus::Done],
            TaskStatus::Done => [TaskStatus::InProgress, TaskStatus::ToDo],
        };
    }

    private static function isAllowed(TaskStatus $from, TaskStatus $to): bool
    {
        return in_array($to, self::targetsFrom($from), true);
    }
}
