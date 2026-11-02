<?php

namespace App\Domain\TaskType\Exception;

/**
 * Thrown when deleting a task type that is still associated with a team or used by a task.
 * Each named constructor has its own message, telling the user what to do first.
 */
final class TaskTypeInUseException extends \DomainException
{
    public static function associatedWithTeams(string $name): self
    {
        return new self(\sprintf('Task type "%s" is still associated with at least one team and cannot be deleted: dissociate it from every team first.', $name));
    }

    public static function usedByTasks(string $name): self
    {
        return new self(\sprintf('Task type "%s" is still used by at least one task (archived ones included) and cannot be deleted: reassign those tasks to another type first.', $name));
    }
}
