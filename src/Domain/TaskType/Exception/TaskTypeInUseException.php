<?php

namespace App\Domain\TaskType\Exception;

/**
 * Thrown when deleting a task type that is still associated with at least one team.
 */
final class TaskTypeInUseException extends \DomainException
{
    public static function associatedWithTeams(string $name): self
    {
        return new self(\sprintf('Task type "%s" is still associated with at least one team and cannot be deleted.', $name));
    }

    public static function usedByTasks(string $name): self
    {
        return new self(\sprintf('Task type "%s" is still used by at least one task and cannot be deleted.', $name));
    }
}
