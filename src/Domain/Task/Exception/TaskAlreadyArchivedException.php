<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when deleting an archived task: archiving is definitive (no restore) and the first
 * archiving (date, comment, author) is kept. HTTP: 409 {"error"}.
 */
final class TaskAlreadyArchivedException extends \DomainException
{
    public static function forTask(string $taskTitle): self
    {
        return new self(\sprintf('Task "%s" is already archived: it can be neither deleted nor restored.', $taskTitle));
    }
}
