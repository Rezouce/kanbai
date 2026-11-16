<?php

namespace App\Domain\Team\Exception;

/**
 * Thrown when archiving a team that has neither a sprint nor a task: delete it instead (TASK 127).
 */
final class TeamNeverHadSprintException extends \DomainException
{
    public static function forTeam(string $name): self
    {
        return new self(\sprintf('Team "%s" has neither a sprint nor a task and cannot be archived: delete it instead.', $name));
    }
}
