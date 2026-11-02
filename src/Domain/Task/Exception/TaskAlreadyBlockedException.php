<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when blocking a task that is already blocked: a task has at most one active blockage.
 */
final class TaskAlreadyBlockedException extends \DomainException
{
    public static function forTask(?int $taskId): self
    {
        return new self(null === $taskId
            ? 'The task is already blocked.'
            : \sprintf('Task #%d is already blocked.', $taskId));
    }
}
