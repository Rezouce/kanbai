<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when the type of a new task, or the type an existing task is moved to, is unknown,
 * soft-deleted or not associated with the team of the task.
 */
final class InvalidTaskTypeException extends \DomainException
{
    public static function notFound(int $typeId): self
    {
        return new self(\sprintf('Task type %d not found.', $typeId));
    }

    public static function deleted(string $typeName): self
    {
        return new self(\sprintf('Task type "%s" is deleted.', $typeName));
    }

    public static function requiredForTeam(string $currentTypeName, string $teamName): self
    {
        return new self(\sprintf('Task type "%s" is not associated with team "%s": choose a type of the new team.', $currentTypeName, $teamName));
    }

    public static function notAssociated(string $typeName, string $teamName): self
    {
        return new self(\sprintf('Task type "%s" is not associated with team "%s".', $typeName, $teamName));
    }
}
