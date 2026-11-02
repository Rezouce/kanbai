<?php

namespace App\Domain\TaskType\Exception;

/**
 * Thrown when a developer who is not a member of a team tries to change the task types
 * associated with that team.
 */
final class NotTeamMemberException extends \DomainException
{
    public static function cannotChangeTaskTypes(string $teamName): self
    {
        return new self(\sprintf('Only members of team "%s" can associate or dissociate its task types.', $teamName));
    }
}
