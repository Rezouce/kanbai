<?php

namespace App\Domain\TaskType\Exception;

/**
 * Thrown when associating a soft-deleted task type with a team.
 */
final class DeletedTaskTypeException extends \DomainException
{
    public static function cannotAssociate(string $name): self
    {
        return new self(\sprintf('Task type "%s" is deleted and cannot be associated with a team.', $name));
    }
}
