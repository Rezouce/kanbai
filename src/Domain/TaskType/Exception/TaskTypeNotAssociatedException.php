<?php

namespace App\Domain\TaskType\Exception;

/**
 * Thrown when a use case needs the association of a task type with a team (e.g. editing
 * its rules) and the type is not associated with that team.
 */
final class TaskTypeNotAssociatedException extends \DomainException
{
    public static function withTeam(string $typeName, string $teamName): self
    {
        return new self(\sprintf('Task type "%s" is not associated with team "%s".', $typeName, $teamName));
    }
}
