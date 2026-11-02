<?php

namespace App\Domain\Team\Exception;

/**
 * Thrown when deleting a team that has (or had) at least one sprint: archive it instead.
 */
final class TeamHasSprintsException extends \DomainException
{
    public static function forTeam(string $name): self
    {
        return new self(\sprintf('Team "%s" has had at least one sprint and cannot be deleted: archive it instead.', $name));
    }
}
