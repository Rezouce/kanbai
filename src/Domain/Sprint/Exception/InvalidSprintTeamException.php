<?php

namespace App\Domain\Sprint\Exception;

/**
 * Thrown when the team chosen for a new sprint is unknown or archived.
 */
final class InvalidSprintTeamException extends \DomainException
{
    public static function notFound(int $teamId): self
    {
        return new self(\sprintf('Team %d not found.', $teamId));
    }

    public static function archived(string $teamName): self
    {
        return new self(\sprintf('Team "%s" is archived: reactivate it to start a sprint.', $teamName));
    }
}
