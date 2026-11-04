<?php

namespace App\Domain\Sprint\Exception;

/**
 * Thrown when a task is added to the active sprint of a team that has none.
 */
final class NoActiveSprintException extends \DomainException
{
    public static function forTeam(string $teamName): self
    {
        return new self(\sprintf('Team "%s" has no active sprint.', $teamName));
    }
}
