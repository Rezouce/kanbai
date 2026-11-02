<?php

namespace App\Domain\TaskType\Exception;

/**
 * Thrown when creating or renaming a task type with a name already used by another
 * non-deleted type, compared case-insensitively after trim.
 */
final class TaskTypeNameAlreadyUsedException extends \DomainException
{
    public static function forName(string $name): self
    {
        return new self(\sprintf('A task type named "%s" already exists.', $name));
    }
}
