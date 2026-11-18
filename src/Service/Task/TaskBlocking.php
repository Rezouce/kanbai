<?php

namespace App\Service\Task;

use App\Domain\Task\Exception\BlockCommentRequiredException;
use App\Domain\Task\Exception\DoneTaskCannotBeBlockedException;
use App\Domain\Task\Exception\TaskAlreadyBlockedException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Domain\Task\Exception\TaskNotInActiveSprintException;
use App\Domain\Task\TaskStatus;
use App\Entity\Blockage;
use App\Entity\Developer;
use App\Entity\Task;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\TaskRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Task blocking use case (TASK 041, API and, later, MCP). Any developer may block any task.
 *
 * Blocking opens a new blockage cycle (Task::block()): the comment, the actor and the date are
 * kept in the task history, closed cycles are never altered. The status is never changed; while
 * blocked, the task cannot change status (TaskStatusTransition) and is never ready for work
 * (ReadyForWork). Checked in this order, a refusal records nothing:
 * 1. blank comment: BlockCommentRequiredException;
 * 2. Done task: DoneTaskCannotBeBlockedException;
 * 3. the task does not take part in an active sprint: TaskNotInActiveSprintException;
 * 4. the task is already blocked: TaskAlreadyBlockedException.
 *
 * Concurrency (lock order: team row, then task row): same transaction as TaskStatusTransition,
 * so the checks are taken on committed data and serialized with status changes and sprint use
 * cases. The task row is locked through TaskRepository::lockById(): a row deleted while the
 * request waited for the lock gives TaskNotFoundException (EntityManager::refresh() would leave
 * the stale entity).
 */
final class TaskBlocking
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SprintOccurrenceRepository $occurrences,
        private readonly TaskRepository $tasks,
    ) {
    }

    /**
     * @throws BlockCommentRequiredException    the comment is blank
     * @throws DoneTaskCannotBeBlockedException the task is Done
     * @throws TaskNotInActiveSprintException   the task is not in an active sprint
     * @throws TaskAlreadyBlockedException      the task is already blocked
     * @throws TaskNotFoundException            the task was deleted since the caller read it (checked under the lock)
     */
    public function block(Task $task, Developer $actor, string $comment): Blockage
    {
        if ('' === trim($comment)) {
            throw BlockCommentRequiredException::forTask($task->getId());
        }

        $connection = $this->entityManager->getConnection();
        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the
        // EntityManager on any exception, refusals included.
        $connection->beginTransaction();

        try {
            $this->entityManager->lock($task->getTeam(), LockMode::PESSIMISTIC_WRITE);
            $this->tasks->lockById($task->getId());

            if (TaskStatus::Done === $task->getStatus()) {
                throw DoneTaskCannotBeBlockedException::forTask($task->getTitle());
            }
            if (!$this->occurrences->isInActiveSprint($task)) {
                throw TaskNotInActiveSprintException::forTask($task->getTitle());
            }

            $blockage = $task->block($this->managed($actor), $comment);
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
     * A detached actor (e.g. loaded before an EntityManager::clear()) is replaced by the managed
     * one, so that the new blockage does not reference an unknown entity.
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
