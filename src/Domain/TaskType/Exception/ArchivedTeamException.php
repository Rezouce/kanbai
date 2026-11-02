<?php

namespace App\Domain\TaskType\Exception;

/**
 * Thrown when associating a task type with an archived team.
 */
final class ArchivedTeamException extends \DomainException
{
    public static function cannotAssociate(string $teamName): self
    {
        return new self(\sprintf('Team "%s" is archived: no task type can be associated with it, reactivate it first.', $teamName));
    }
}
