<?php

namespace App\Domain\TaskType\Exception;

/**
 * Thrown when the replacement type given to reassign the tasks of a dissociated type is
 * unusable: the dissociated type itself, a soft-deleted type, or a type not associated with
 * the team.
 */
final class InvalidReplacementTaskTypeException extends \DomainException
{
    public static function sameType(string $typeName): self
    {
        return new self(\sprintf('Task type "%s" cannot replace itself: choose another type of the team.', $typeName));
    }

    public static function deleted(string $replacementName): self
    {
        return new self(\sprintf('Task type "%s" is deleted and cannot be used as a replacement.', $replacementName));
    }

    public static function notAssociated(string $replacementName, string $teamName): self
    {
        return new self(\sprintf('Task type "%s" is not associated with team "%s" and cannot be used as a replacement: associate it first.', $replacementName, $teamName));
    }
}
