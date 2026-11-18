<?php

namespace App\Service\Task;

use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Domain\Task\Exception\ArchivedTaskException;
use App\Domain\Task\Exception\BlockedTaskAssignmentChangeException;
use App\Entity\Developer;
use App\Entity\Task;
use App\Repository\TaskRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Task assignments use case (TASK 033, API and, later, MCP). Every operation flushes.
 *
 * - A developer only assigns HIMSELF (assignSelf()), appended at the end of the assignment
 *   order; idempotent. There is deliberately no operation assigning someone else.
 * - Any developer removes any assignee (himself, another one, a deactivated one); no-op when
 *   not assigned.
 * - The actor must be active (InactiveDeveloperException); deactivated assignees stay assigned.
 * - Neither the approvals nor the status change; any task (backlog, active sprint) except an archived
 *   one, which is read only (TASK 118): ArchivedTaskException, even for a call without actual change.
 * - A blocked task keeps its assignees (TASK 043): an actual change throws
 *   BlockedTaskAssignmentChangeException, nothing changed; a call without actual change stays a
 *   no-op. Only the unblocking (TASK 042) changes them, through assignSelfToUnblock() /
 *   replaceFirstToUnblock() (the latter gives the actor the position of the first assignee).
 *
 * Concurrency: inside a transaction, the task row is locked (SELECT ... FOR UPDATE) and
 * reloaded, which also replaces its assignments collection with the committed rows, so the
 * decision (already assigned? last position?) is taken on what concurrent requests committed,
 * and the given Task reflects it afterwards. Pending, unflushed changes of the Task are
 * discarded by that reload: callers must not mix them with these operations.
 * Developers given detached are resolved to their managed instance.
 * Each operation is its own flush: an unassign then a re-assign of the same developer in a
 * single flush would violate the unique (task, developer) constraint (inserts run before
 * deletes).
 */
final class TaskAssignments
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TaskRepository $tasks,
    ) {
    }

    /**
     * @throws InactiveDeveloperException
     * @throws BlockedTaskAssignmentChangeException the task is blocked and the actor is not assigned
     */
    public function assignSelf(Task $task, Developer $actor): void
    {
        $this->doAssignSelf($task, $actor, unblocking: false);
    }

    /**
     * @throws InactiveDeveloperException
     * @throws BlockedTaskAssignmentChangeException the task is blocked and $assignee is assigned
     */
    public function unassign(Task $task, Developer $assignee, Developer $actor): void
    {
        $this->doUnassign($task, $assignee, $actor, unblocking: false);
    }

    /**
     * assignSelf() allowed on a blocked task: the assignment choice of the unblocking (TASK 042),
     * to be called by App\Service\Task\TaskUnblocking only, before it unblocks the task.
     *
     * @internal
     *
     * @throws InactiveDeveloperException
     */
    public function assignSelfToUnblock(Task $task, Developer $actor): void
    {
        $this->doAssignSelf($task, $actor, unblocking: true);
    }

    /**
     * The "replace first" choice of the unblocking (TASK 042 / TASK 194), to be called by
     * App\Service\Task\TaskUnblocking only: the actor takes the position of the first assignee
     * (deactivated included), who is removed; the other assignees keep their order. Single
     * flush (two different developers: no unique (task, developer) conflict), then the task is
     * refreshed so its assignments collection is in the stored order. No-op on a task without
     * assignee or when the actor is already assigned.
     *
     * @internal
     *
     * @throws InactiveDeveloperException
     */
    public function replaceFirstToUnblock(Task $task, Developer $actor): void
    {
        $actor = $this->managed($actor);
        $this->assertActive($actor);

        $this->inLockedTransaction($task, static function () use ($task, $actor): void {
            self::assertNotArchived($task);
            $assignees = $task->getAssignees();
            if ([] === $assignees) {
                return;
            }
            $task->replaceAssignee($assignees[0], $actor);
        });
        $this->entityManager->refresh($task);
    }

    private function doAssignSelf(Task $task, Developer $actor, bool $unblocking): void
    {
        $actor = $this->managed($actor);
        $this->assertActive($actor);

        $this->inLockedTransaction($task, static function () use ($task, $actor, $unblocking): void {
            self::assertNotArchived($task);
            if ($task->isAssignedTo($actor)) {
                return;
            }
            if ($task->isBlocked() && !$unblocking) {
                throw BlockedTaskAssignmentChangeException::forTask($task->getTitle());
            }
            $task->assign($actor);
        });
    }

    private function doUnassign(Task $task, Developer $assignee, Developer $actor, bool $unblocking): void
    {
        $this->assertActive($this->managed($actor));
        $assignee = $this->managed($assignee);

        $this->inLockedTransaction($task, static function () use ($task, $assignee, $unblocking): void {
            self::assertNotArchived($task);
            if (!$task->isAssignedTo($assignee)) {
                return;
            }
            if ($task->isBlocked() && !$unblocking) {
                throw BlockedTaskAssignmentChangeException::forTask($task->getTitle());
            }
            $task->unassign($assignee);
        });
    }

    /** Checked on the reloaded task, under the lock: a concurrent archiving is seen. */
    private static function assertNotArchived(Task $task): void
    {
        if ($task->isArchived()) {
            throw ArchivedTaskException::forReadOnly($task->getTitle());
        }
    }

    /**
     * Locks and reloads the task (TaskNotFoundException when it was deleted meanwhile), applies $change, then flushes. Explicit DBAL transaction rather
     * than wrapInTransaction(), which closes the EntityManager on any exception, refusals included.
     */
    private function inLockedTransaction(Task $task, \Closure $change): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $this->tasks->lockById($task->getId());
            $change();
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
     * Task::assign() / unassign() compare developers by identity: a detached instance (e.g.
     * loaded before an EntityManager::clear()) is replaced by the managed one.
     */
    private function managed(Developer $developer): Developer
    {
        if ($this->entityManager->contains($developer)) {
            return $developer;
        }

        return $this->entityManager->find(Developer::class, $developer->getId())
            ?? throw new \InvalidArgumentException(\sprintf('Unknown developer %d.', (int) $developer->getId()));
    }

    private function assertActive(Developer $actor): void
    {
        if (!$actor->isActive()) {
            throw InactiveDeveloperException::forDeveloper($actor->getId());
        }
    }
}
