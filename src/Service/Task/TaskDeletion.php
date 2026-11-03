<?php

namespace App\Service\Task;

use App\Domain\Task\Exception\DeletionCommentRequiredException;
use App\Domain\Task\Exception\DoneTaskCannotBeDeletedException;
use App\Domain\Task\Exception\TaskAlreadyArchivedException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
use App\Domain\Task\TaskDeletionOutcome;
use App\Domain\Task\TaskStatus;
use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Developer;
use App\Entity\Task;
use App\Repository\AttachmentRepository;
use App\Repository\CommentRepository;
use App\Repository\SprintOccurrenceRepository;
use App\Service\Attachment\AttachmentStorage;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Task deletion use case (TASK 034, API and, later, MCP). Any developer may delete any task.
 * Rules, checked in this order (a refusal changes nothing):
 *
 * 1. archived task: TaskAlreadyArchivedException (archiving is definitive, no restore, the
 *    first archiving is kept);
 * 2. Done task, whatever its sprint history: DoneTaskCannotBeDeletedException;
 * 3. task in an active sprint: TaskLockedInActiveSprintException;
 * 4. task that has taken part in a sprint (all closed): ARCHIVED, never physically deleted;
 *    the comment is mandatory (null or blank: DeletionCommentRequiredException) and kept with
 *    the actor on the task (Task::archive()); content and sprint occurrences are kept;
 * 5. otherwise PHYSICALLY deleted: the database cascades the rows (comments, attachments of
 *    every context, approvals, assignments, blockages), the attachment files are deleted
 *    after the commit (AttachmentStorage::deleteFiles()); the comment is ignored.
 *
 * Concurrency (lock order of TaskEditing / TaskCreation: team row first): one explicit
 * transaction locks the task's team row (FOR UPDATE), so the active sprint check is
 * serialized with the sprint use cases taking that lock, then the task row (refresh FOR
 * UPDATE, reloading status and archiving), so two concurrent deletions / a status change
 * cannot interleave with the checks.
 */
final class TaskDeletion
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SprintOccurrenceRepository $occurrences,
        private readonly AttachmentRepository $attachments,
        private readonly CommentRepository $comments,
        private readonly AttachmentStorage $storage,
    ) {
    }

    /**
     * @throws TaskAlreadyArchivedException      the task is archived
     * @throws DoneTaskCannotBeDeletedException  the task is Done
     * @throws TaskLockedInActiveSprintException the task is in an active sprint
     * @throws DeletionCommentRequiredException  the task is archived and the comment is null or blank
     */
    public function delete(Task $task, Developer $actor, ?string $comment): TaskDeletionOutcome
    {
        $connection = $this->entityManager->getConnection();
        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the
        // EntityManager on any exception, refusals included.
        $connection->beginTransaction();

        try {
            $this->entityManager->lock($task->getTeam(), LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($task, LockMode::PESSIMISTIC_WRITE);

            if ($task->isArchived()) {
                throw TaskAlreadyArchivedException::forTask($task->getTitle());
            }
            if (TaskStatus::Done === $task->getStatus()) {
                throw DoneTaskCannotBeDeletedException::forTask($task->getTitle());
            }
            if ($this->occurrences->isInActiveSprint($task)) {
                throw TaskLockedInActiveSprintException::forTask($task->getTitle());
            }

            if ($this->occurrences->hasParticipatedInASprint($task)) {
                if (null === $comment || '' === trim($comment)) {
                    throw DeletionCommentRequiredException::forTask($task->getTitle());
                }

                $task->archive($actor, $comment);
                $this->entityManager->flush();
                $connection->commit();

                return TaskDeletionOutcome::Archived;
            }

            // Collected before the removal: the database cascade only deletes the rows.
            $attachments = $this->attachments->findAllByTask($task);
            $comments = $this->comments->findByTask($task);
            $this->entityManager->remove($task);
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }

        $this->detachCascadedEntities([...$attachments, ...$comments]);
        $this->storage->deleteFiles($attachments);

        return TaskDeletionOutcome::Deleted;
    }

    /**
     * The rows deleted by the database cascade must not stay managed (a later flush or lazy
     * load would hit missing rows).
     *
     * @param list<Attachment|Comment> $entities
     */
    private function detachCascadedEntities(array $entities): void
    {
        foreach ($entities as $entity) {
            $this->entityManager->detach($entity);
        }
    }
}
