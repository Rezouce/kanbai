<?php

namespace App\Service\Task;

use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Domain\Task\Exception\ArchivedTaskException;
use App\Domain\Task\Exception\TaskNotBlockedException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Domain\Task\Exception\UnblockAssignmentRequiredException;
use App\Domain\Task\UnblockAssignment;
use App\Entity\Blockage;
use App\Entity\Developer;
use App\Entity\Task;
use App\Repository\TaskRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Task unblocking use case (TASK 042, API and, later, MCP). Only an assignee unblocks a task.
 *
 * Checked in this order, a refusal changes nothing:
 * 0. the actor is deactivated: InactiveDeveloperException;
 * 1. the task is archived (read only, TASK 147 / TASK 118): ArchivedTaskException;
 * 2. the task is not blocked: TaskNotBlockedException;
 * 3. the actor is not assigned and gives no choice, or chooses ReplaceFirst on a task without
 *    assignee: UnblockAssignmentRequiredException (with the available options).
 *
 * A non-assignee first takes an assignment through TaskAssignments (each step its own flush: an
 * unassign then an assign in a single flush would violate the unique (task, developer)
 * constraint): AssignSelf appends him; ReplaceFirst removes the first assignee (deactivated
 * included) then appends him, the other assignees keeping their order. An assignee's choice is
 * ignored. The blockage is then closed (unblockedBy, unblockedAt; the blocking data is kept).
 * The status is unchanged (blocking never changed it); Ready for work is computed, not stored.
 *
 * Concurrency: one explicit transaction locks the task row (TaskRepository::lockById(), FOR UPDATE, reloading
 * blocking and assignees; TaskNotFoundException when the row is gone), so the checks are taken on committed data.
 * Developers given detached are resolved to their managed instance.
 */
final class TaskUnblocking
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TaskAssignments $assignments,
        private readonly TaskRepository $tasks,
    ) {
    }

    /**
     * @throws ArchivedTaskException              the task is archived (checked under the lock, before the blocked check)
     * @throws TaskNotBlockedException            the task is not blocked
     * @throws UnblockAssignmentRequiredException the actor is not assigned and has no usable choice
     * @throws InactiveDeveloperException         the actor is deactivated (checked first, whatever the choice)
     * @throws TaskNotFoundException              the task was deleted since the caller read it
     */
    public function unblock(Task $task, Developer $actor, ?UnblockAssignment $assignment = null): Blockage
    {
        $actor = $this->managed($actor);
        if (!$actor->isActive()) {
            throw InactiveDeveloperException::forDeveloper($actor->getId());
        }

        $connection = $this->entityManager->getConnection();
        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the
        // EntityManager on any exception, refusals included.
        $connection->beginTransaction();

        try {
            $this->tasks->lockById($task->getId());

            if ($task->isArchived()) {
                throw ArchivedTaskException::forReadOnly($task->getTitle());
            }

            if (!$task->isBlocked()) {
                throw TaskNotBlockedException::forTask($task->getId());
            }

            if (!$task->isAssignedTo($actor)) {
                $assignees = $task->getAssignees();
                if (null === $assignment || (UnblockAssignment::ReplaceFirst === $assignment && [] === $assignees)) {
                    throw UnblockAssignmentRequiredException::forTask($task->getId(), [] !== $assignees);
                }

                if (UnblockAssignment::ReplaceFirst === $assignment) {
                    $this->assignments->unassignToUnblock($task, $assignees[0], $actor);
                }
                $this->assignments->assignSelfToUnblock($task, $actor);
            }

            $blockage = $task->unblock($actor);
            $this->entityManager->flush();
            $connection->commit();

            return $blockage;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $exception;
        }
    }

    /**
     * Task::isAssignedTo() compares developers by identity: a detached instance (e.g. loaded
     * before an EntityManager::clear()) is replaced by the managed one.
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
