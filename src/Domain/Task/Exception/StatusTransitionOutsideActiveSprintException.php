<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when the status of a task that does not take part in an active sprint (backlog, or closed sprints only)
 * is changed (TASK 119; a Done task keeps ReopeningOutsideActiveSprintException). HTTP: 409 {"error", "code": CODE}.
 */
final class StatusTransitionOutsideActiveSprintException extends \DomainException
{
    public const string CODE = 'status_transition_outside_active_sprint';

    public static function forTask(string $taskTitle): self
    {
        return new self(\sprintf('Task "%s" is not in an active sprint: its status cannot change.', $taskTitle));
    }
}
