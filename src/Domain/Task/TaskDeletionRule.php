<?php

namespace App\Domain\Task;

use App\Domain\Task\Exception\DeletionCommentRequiredException;
use App\Domain\Task\Exception\DoneTaskCannotBeDeletedException;
use App\Domain\Task\Exception\TaskAlreadyArchivedException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
use App\Entity\Task;

/**
 * Pure deletion / archiving rule of a task (TASK 108), applied by TaskDeletion under its locks.
 * Checked in order: archived, Done, in an active sprint, missing comment (when the task has
 * taken part in a sprint: Archived), otherwise Deleted. It changes nothing on the task.
 */
final class TaskDeletionRule
{
    private function __construct()
    {
    }

    /**
     * The outcome a deletion would have, the comment aside (TASK 175, exposed by the task detail
     * actions): null when it is refused (archived, Done, in an active sprint), Archived when the
     * task has taken part in a sprint, otherwise Deleted.
     */
    public static function outcomeFor(Task $task, bool $inActiveSprint, bool $hasParticipatedInASprint): ?TaskDeletionOutcome
    {
        if ($task->isArchived() || TaskStatus::Done === $task->getStatus() || $inActiveSprint) {
            return null;
        }

        return $hasParticipatedInASprint ? TaskDeletionOutcome::Archived : TaskDeletionOutcome::Deleted;
    }

    /**
     * @throws TaskAlreadyArchivedException      the task is archived
     * @throws DoneTaskCannotBeDeletedException  the task is Done
     * @throws TaskLockedInActiveSprintException the task is in an active sprint
     * @throws DeletionCommentRequiredException  the task must be archived and the comment is null or blank
     */
    public static function decide(Task $task, bool $inActiveSprint, bool $hasParticipatedInASprint, ?string $comment): TaskDeletionOutcome
    {
        if ($task->isArchived()) {
            throw TaskAlreadyArchivedException::forTask($task->getTitle());
        }
        if (TaskStatus::Done === $task->getStatus()) {
            throw DoneTaskCannotBeDeletedException::forTask($task->getTitle());
        }
        if ($inActiveSprint) {
            throw TaskLockedInActiveSprintException::forTask($task->getTitle());
        }
        if (TaskDeletionOutcome::Deleted === self::outcomeFor($task, $inActiveSprint, $hasParticipatedInASprint)) {
            return TaskDeletionOutcome::Deleted;
        }
        if (null === $comment || '' === trim($comment)) {
            throw DeletionCommentRequiredException::forTask($task->getTitle());
        }

        return TaskDeletionOutcome::Archived;
    }
}
