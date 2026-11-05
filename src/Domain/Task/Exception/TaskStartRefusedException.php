<?php

namespace App\Domain\Task\Exception;

use App\Domain\Task\TaskStatus;

/**
 * Thrown when the MCP refuses to start a task (TASK 065), on top of the status transition rules.
 */
final class TaskStartRefusedException extends \DomainException
{
    public static function notToDo(string $taskTitle, TaskStatus $current): self
    {
        return new self(\sprintf('Task "%s" is %s: only a To do task can be started.', $taskTitle, $current->value));
    }

    public static function assignedToOthers(string $taskTitle): self
    {
        return new self(\sprintf('Task "%s" is assigned to other developers: it cannot be started by you.', $taskTitle));
    }
}
