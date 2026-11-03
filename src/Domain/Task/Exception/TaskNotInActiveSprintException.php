<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when blocking a task that does not take part in an active sprint (closed sprint, or no
 * sprint at all) (TASK 041). HTTP: 409 {"error"}.
 */
final class TaskNotInActiveSprintException extends \DomainException
{
    public static function forTask(string $taskTitle): self
    {
        return new self(\sprintf('Task "%s" is not in an active sprint: it cannot be blocked.', $taskTitle));
    }
}
