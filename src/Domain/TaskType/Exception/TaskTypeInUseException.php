<?php

namespace App\Domain\TaskType\Exception;

/**
 * Thrown when deleting a task type that is still used by a task.
 * The message tells the user what to do first.
 */
final class TaskTypeInUseException extends \DomainException
{
    public static function usedByTasks(string $name): self
    {
        return new self(\sprintf('Task type "%s" is still used by at least one task (archived ones included) and cannot be deleted: reassign those tasks to another type first.', $name));
    }
}
