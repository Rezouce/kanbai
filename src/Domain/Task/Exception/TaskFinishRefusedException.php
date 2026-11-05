<?php

namespace App\Domain\Task\Exception;

use App\Domain\Task\TaskStatus;

/**
 * Thrown when the MCP refuses to finish a task (TASK 066), on top of the status transition rules.
 */
final class TaskFinishRefusedException extends \DomainException
{
    public static function notInProgress(string $taskTitle, TaskStatus $current): self
    {
        return new self(\sprintf('Task "%s" is %s: only an In progress task can be finished.', $taskTitle, $current->value));
    }

    public static function notAssigned(string $taskTitle): self
    {
        return new self(\sprintf('Task "%s" is not assigned to you: only one of its assignees can finish it.', $taskTitle));
    }
}
