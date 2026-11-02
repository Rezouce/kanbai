<?php

namespace App\Domain\Team\Exception;

/**
 * Thrown when deleting a team still referenced by at least one task (archived ones included).
 */
final class TeamHasTasksException extends \DomainException
{
    public static function forTeam(string $name): self
    {
        return new self(\sprintf('Team "%s" still has tasks and cannot be deleted: move or delete them first.', $name));
    }
}
