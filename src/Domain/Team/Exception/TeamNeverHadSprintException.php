<?php

namespace App\Domain\Team\Exception;

/**
 * Thrown when archiving a team that never had a sprint: delete it instead.
 */
final class TeamNeverHadSprintException extends \DomainException
{
    public static function forTeam(string $name): self
    {
        return new self(\sprintf('Team "%s" never had a sprint and cannot be archived: delete it instead.', $name));
    }
}
