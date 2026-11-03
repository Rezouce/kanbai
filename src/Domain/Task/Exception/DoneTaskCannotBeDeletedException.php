<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when deleting a Done task, whatever its sprint history: a Done task is never deleted
 * nor archived. HTTP: 409 {"error"}.
 */
final class DoneTaskCannotBeDeletedException extends \DomainException
{
    public static function forTask(string $taskTitle): self
    {
        return new self(\sprintf('Task "%s" is done: a done task cannot be deleted.', $taskTitle));
    }
}
