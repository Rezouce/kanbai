<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when the team of a new task, or the team an existing task is moved to, is unknown or
 * archived, or (team change) is already the team of the task.
 */
final class InvalidTaskTeamException extends \DomainException
{
    public static function sameTeam(string $teamName): self
    {
        return new self(\sprintf('The task already belongs to team "%s".', $teamName));
    }

    public static function archivedTarget(string $teamName): self
    {
        return new self(\sprintf('Team "%s" is archived: tasks cannot be moved to it.', $teamName));
    }

    public static function notFound(int $teamId): self
    {
        return new self(\sprintf('Team %d not found.', $teamId));
    }

    public static function notMember(int $teamId): self
    {
        return new self(sprintf('Team %d is not one of your teams.', $teamId));
    }

    public static function archived(string $teamName): self
    {
        return new self(\sprintf('Team "%s" is archived: reactivate it to create tasks in it.', $teamName));
    }
}
