<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when unblocking a task that is not blocked.
 */
final class TaskNotBlockedException extends \DomainException
{
    public static function forTask(?int $taskId): self
    {
        return new self(null === $taskId
            ? 'The task is not blocked.'
            : \sprintf('Task #%d is not blocked.', $taskId));
    }
}
