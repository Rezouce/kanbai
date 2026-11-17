<?php

namespace App\Domain\Sprint\Exception;

/**
 * Thrown when a task submitted to start a sprint is not in the backlog of the team (unknown,
 * other team, Done or archived).
 */
final class InvalidSprintStartTaskException extends \DomainException
{
    public const string CODE = 'task_not_in_backlog';

    public static function notInBacklog(int $taskId): self
    {
        return new self(\sprintf('Task %d is not a task of the team backlog.', $taskId));
    }
}
