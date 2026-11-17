<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when a task keeps changing team concurrently (team change, backlog reordering) after the retries
 * of the service (TASK 183). HTTP: 409 {"error", "code": CODE}; the client reloads the task and retries.
 */
final class ConcurrentTaskTeamChangeException extends \DomainException
{
    public const string CODE = 'concurrent_modification';

    public static function forTask(string $taskTitle): self
    {
        return new self(\sprintf('Task "%s" keeps changing team concurrently: reload it and retry.', $taskTitle));
    }
}
