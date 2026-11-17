<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when a task taking part in an active sprint (a sprint not closed yet) is the target
 * of an operation reserved to backlog tasks: editing its fields (TASK 031), changing its team
 * (TASK 032), deleting it (TASK 034). HTTP: 409 {"error"}. The task is editable again once
 * all its sprints are closed (it is then back in the backlog).
 */
final class TaskLockedInActiveSprintException extends \DomainException
{
    public const string CODE = 'task_locked_in_active_sprint';

    public static function forTask(string $taskTitle): self
    {
        return new self(\sprintf('Task "%s" is in an active sprint: it is locked until the sprint is closed.', $taskTitle));
    }
}
