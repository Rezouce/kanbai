<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when a task disappeared (deleted) between the moment a request read it and the moment
 * a use case locked its row to write. HTTP: 404 {"error"}; MCP: "Task not found.".
 */
final class TaskNotFoundException extends \DomainException
{
    public const string CODE = 'task_not_found';

    public static function forId(?int $taskId): self
    {
        return new self(null === $taskId ? 'Task not found.' : \sprintf('Task #%d not found.', $taskId));
    }
}
