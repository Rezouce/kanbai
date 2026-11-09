<?php

namespace App\Domain\Task;

use App\Domain\Task\Exception\TaskLockedAfterClosingException;
use App\Entity\Task;

/**
 * Pure closing lock of a task (TASK 117): a Done task that has taken part in a closed sprint is
 * frozen (title, description, DoD, story points, project, team, type, attachments, approvals),
 * unless it is back in an active sprint, where the active sprint rules apply instead.
 * Assignments and comments are not concerned. It changes nothing on the task.
 */
final class ClosedTaskLockRule
{
    private function __construct()
    {
    }

    public static function isLocked(Task $task, bool $inActiveSprint, bool $hasTakenPartInAClosedSprint): bool
    {
        return TaskStatus::Done === $task->getStatus() && $hasTakenPartInAClosedSprint && !$inActiveSprint;
    }

    /**
     * @throws TaskLockedAfterClosingException the task is frozen
     */
    public static function assertNotLocked(Task $task, bool $inActiveSprint, bool $hasTakenPartInAClosedSprint): void
    {
        if (self::isLocked($task, $inActiveSprint, $hasTakenPartInAClosedSprint)) {
            throw TaskLockedAfterClosingException::forTask($task->getTitle());
        }
    }
}
