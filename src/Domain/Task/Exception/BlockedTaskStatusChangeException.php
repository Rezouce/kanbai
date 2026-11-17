<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when the status of a blocked task is changed (TASK 040). HTTP: 409 {"error"}.
 * The task stays blocked and keeps its status (blocking replaces the visible status, it is not a column).
 */
final class BlockedTaskStatusChangeException extends \DomainException
{
    public const string CODE = 'task_blocked';

    public static function forTask(string $taskTitle): self
    {
        return new self(\sprintf('Task "%s" is blocked: its status cannot change until it is unblocked.', $taskTitle));
    }
}
