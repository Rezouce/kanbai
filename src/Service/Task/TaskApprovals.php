<?php

namespace App\Service\Task;

use App\Domain\Task\Exception\ArchivedTaskException;
use App\Domain\Task\ClosedTaskLockRule;
use App\Domain\Task\Exception\CreatorCannotApproveException;
use App\Domain\Task\Exception\TaskLockedAfterClosingException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Entity\Developer;
use App\Entity\Task;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\TaskRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Task approvals use case (TASK 038, API and, later, MCP). Every operation flushes.
 *
 * - A developer only approves or withdraws HIMSELF. There is deliberately no operation acting
 *   on behalf of someone else.
 * - Approving is idempotent (the original approval is kept); the creator never approves
 *   (CreatorCannotApproveException). Withdrawing without an approval is a no-op.
 * - Archived tasks cannot change approvals (ArchivedTaskException), for both operations.
 * - Frozen tasks (Done, closed sprint, TASK 117) cannot change approvals (TaskLockedAfterClosingException).
 * - Blocked tasks and tasks in an active sprint are allowed. Approvals do not create comments.
 *
 * Concurrency: inside a transaction, the task row is locked (SELECT ... FOR UPDATE) and
 * reloaded, which also replaces its approvals collection with the committed rows, so the
 * decision is taken on what concurrent requests committed, and the given Task reflects it
 * afterwards. Pending, unflushed changes of the Task are discarded by that reload.
 * Developers given detached are resolved to their managed instance.
 */
final class TaskApprovals
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SprintOccurrenceRepository $occurrences,
        private readonly TaskRepository $tasks,
    ) {
    }

    /**
     * @throws CreatorCannotApproveException when the actor is the task creator
     * @throws ArchivedTaskException         when the task is archived
     * @throws TaskLockedAfterClosingException when the task is Done in a closed sprint (TASK 117)
     * @throws TaskNotFoundException            when the task was deleted while waiting for its lock
     */
    public function approve(Task $task, Developer $actor): void
    {
        $actor = $this->managed($actor);

        $this->inTransaction($task, static fn () => $task->approve($actor));
    }

    /**
     * @throws ArchivedTaskException when the task is archived
     * @throws TaskLockedAfterClosingException when the task is Done in a closed sprint (TASK 117)
     * @throws TaskNotFoundException            when the task was deleted while waiting for its lock
     */
    public function withdraw(Task $task, Developer $actor): void
    {
        $actor = $this->managed($actor);

        $this->inTransaction($task, static fn () => $task->withdrawApproval($actor));
    }

    /**
     * @param \Closure(): mixed $change applied on the locked, reloaded task, once the checks passed
     */
    private function inTransaction(Task $task, \Closure $change): void
    {
        $connection = $this->entityManager->getConnection();
        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the
        // EntityManager on any exception, refusals included.
        $connection->beginTransaction();

        try {
            $this->lockAndReload($task);
            $this->assertNotArchived($task);
            $this->assertNotFrozen($task);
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

    private function assertNotArchived(Task $task): void
    {
        if ($task->isArchived()) {
            throw ArchivedTaskException::forTask($task->getId());
        }
    }

    private function assertNotFrozen(Task $task): void
    {
        ClosedTaskLockRule::assertNotLocked(
            $task,
            $this->occurrences->isInActiveSprint($task),
            $this->occurrences->hasTakenPartInAClosedSprint($task),
        );
    }

    private function lockAndReload(Task $task): void
    {
        // Locks through the repository: a row deleted meanwhile is reported (TaskNotFoundException).
        $this->tasks->lockById($task->getId());
        // The row is locked: this reload (no lock mode) replaces the approvals collection with the committed rows.
        $this->entityManager->refresh($task);
    }

    /**
     * Task::approve() / withdrawApproval() compare developers by identity: a detached instance
     * (e.g. loaded before an EntityManager::clear()) is replaced by the managed one.
     */
    private function managed(Developer $developer): Developer
    {
        if ($this->entityManager->contains($developer)) {
            return $developer;
        }

        return $this->entityManager->find(Developer::class, $developer->getId())
            ?? throw new \InvalidArgumentException(\sprintf('Unknown developer %d.', (int) $developer->getId()));
    }
}
