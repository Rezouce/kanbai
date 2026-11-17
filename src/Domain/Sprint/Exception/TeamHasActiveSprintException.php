<?php

namespace App\Domain\Sprint\Exception;

/**
 * Thrown when starting a sprint for a team that already has an active one (one active sprint
 * per team).
 */
final class TeamHasActiveSprintException extends \DomainException
{
    public const string CODE = 'team_has_active_sprint';

    public static function forTeam(string $teamName): self
    {
        return new self(\sprintf('Team "%s" already has an active sprint: close it first.', $teamName));
    }
}
