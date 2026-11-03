<?php

namespace App\Service\Task;

use App\Domain\Task\Exception\ArchivedTaskException;
use App\Domain\Task\Exception\CreatorCannotApproveException;
use App\Entity\Developer;
use App\Entity\Task;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Task approvals use case (TASK 038, API and, later, MCP). Every operation flushes.
 *
 * - A developer only approves or withdraws HIMSELF. There is deliberately no operation acting
 *   on behalf of someone else.
 * - Approving is idempotent (the original approval is kept); the creator never approves
 *   (CreatorCannotApproveException). Withdrawing without an approval is a no-op.
 * - Archived tasks cannot change approvals (ArchivedTaskException), for both operations.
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
    ) {
    }

    /**
     * @throws CreatorCannotApproveException when the actor is the task creator
     * @throws ArchivedTaskException         when the task is archived
     */
    public function approve(Task $task, Developer $actor): void
    {
        $actor = $this->managed($actor);

        $this->entityManager->wrapInTransaction(function () use ($task, $actor): void {
            $this->lockAndReload($task);
            $this->assertNotArchived($task);
            $task->approve($actor);
            $this->entityManager->flush();
        });
    }

    /**
     * @throws ArchivedTaskException when the task is archived
     */
    public function withdraw(Task $task, Developer $actor): void
    {
        $actor = $this->managed($actor);

        $this->entityManager->wrapInTransaction(function () use ($task, $actor): void {
            $this->lockAndReload($task);
            $this->assertNotArchived($task);
            $task->withdrawApproval($actor);
            $this->entityManager->flush();
        });
    }

    private function assertNotArchived(Task $task): void
    {
        if ($task->isArchived()) {
            throw ArchivedTaskException::forTask($task->getId());
        }
    }

    private function lockAndReload(Task $task): void
    {
        $this->entityManager->refresh($task, LockMode::PESSIMISTIC_WRITE);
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
