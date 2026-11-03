<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when blocking a Done task (TASK 041): only To do and In progress tasks may be blocked.
 * HTTP: 409 {"error"}.
 */
final class DoneTaskCannotBeBlockedException extends \DomainException
{
    public static function forTask(string $taskTitle): self
    {
        return new self(\sprintf('Task "%s" is done: it cannot be blocked.', $taskTitle));
    }
}
