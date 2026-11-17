<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when a Done task that does not take part in an active sprint (closed sprint, or no
 * sprint at all) is moved to another status (TASK 040). HTTP: 409 {"error"}.
 */
final class ReopeningOutsideActiveSprintException extends \DomainException
{
    public const string CODE = 'reopening_outside_active_sprint';

    public static function forTask(string $taskTitle): self
    {
        return new self(\sprintf('Task "%s" is done and not in an active sprint: it cannot be reopened.', $taskTitle));
    }
}
