<?php

namespace App\Domain\TaskType\Exception;

/**
 * Thrown when dissociating a task type from a team while tasks of that team (archived ones
 * included) still use it. Reassigning those tasks comes with TASK 024.
 */
final class TaskTypeStillUsedByTeamTasksException extends \DomainException
{
    public static function forTeam(string $typeName, string $teamName): self
    {
        return new self(\sprintf('Task type "%s" is still used by tasks of team "%s" (archived ones included) and cannot be dissociated from it: reassign those tasks to another type first.', $typeName, $teamName));
    }
}
