<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when the team of a new task is unknown or archived.
 */
final class InvalidTaskTeamException extends \DomainException
{
    public static function notFound(int $teamId): self
    {
        return new self(\sprintf('Team %d not found.', $teamId));
    }

    public static function archived(string $teamName): self
    {
        return new self(\sprintf('Team "%s" is archived: reactivate it to create tasks in it.', $teamName));
    }
}
