<?php

namespace App\Service\Task;

use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Entity\Developer;
use App\Entity\Task;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Task assignments use case (TASK 033, API and, later, MCP). Every operation flushes.
 *
 * - A developer only assigns HIMSELF (assignSelf()), appended at the end of the assignment
 *   order; idempotent. There is deliberately no operation assigning someone else.
 * - Any developer removes any assignee (himself, another one, a deactivated one); no-op when
 *   not assigned.
 * - The actor must be active (InactiveDeveloperException); deactivated assignees stay assigned.
 * - Neither the approvals nor the status change; any task (backlog, active sprint, archived).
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
    ) {
    }

    /**
     * @throws InactiveDeveloperException
     */
    public function assignSelf(Task $task, Developer $actor): void
    {
        $actor = $this->managed($actor);
        $this->assertActive($actor);

        $this->entityManager->wrapInTransaction(function () use ($task, $actor): void {
            $this->lockAndReload($task);
            $task->assign($actor);
            $this->entityManager->flush();
        });
    }

    /**
     * @throws InactiveDeveloperException
     */
    public function unassign(Task $task, Developer $assignee, Developer $actor): void
    {
        $this->assertActive($this->managed($actor));
        $assignee = $this->managed($assignee);

        $this->entityManager->wrapInTransaction(function () use ($task, $assignee): void {
            $this->lockAndReload($task);
            $task->unassign($assignee);
            $this->entityManager->flush();
        });
    }

    private function lockAndReload(Task $task): void
    {
        $this->entityManager->refresh($task, LockMode::PESSIMISTIC_WRITE);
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
