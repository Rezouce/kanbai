<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when the project of a new task is missing, ambiguous (both an id and a name),
 * unknown or archived, or when the project a task is moved to is unknown or archived.
 */
final class InvalidTaskProjectException extends \DomainException
{
    public static function exactlyOneRequired(): self
    {
        return new self('A task needs exactly one of a project id or a project name.');
    }

    public static function blankName(): self
    {
        return new self('The project name cannot be blank.');
    }

    public static function invalidName(string $reason): self
    {
        return new self(\sprintf('Invalid project name: %s', $reason));
    }

    /** The name was taken concurrently by a writer that bypassed the project name lock. */
    public static function nameTaken(string $projectName, \Throwable $previous): self
    {
        return new self(\sprintf('A project named "%s" was created concurrently, retry.', $projectName), previous: $previous);
    }

    public static function notFound(int $projectId): self
    {
        return new self(\sprintf('Project %d not found.', $projectId));
    }

    public static function archived(string $projectName): self
    {
        return new self(\sprintf('Project "%s" is archived: reactivate it to put tasks in it.', $projectName));
    }
}
