<?php

namespace App\Domain\Sprint\Exception;

/**
 * Thrown when closing a sprint that is already closed: a sprint ends only once.
 */
final class SprintAlreadyClosedException extends \DomainException
{
    public static function forSprint(?int $sprintId): self
    {
        return new self(null === $sprintId
            ? 'The sprint is already closed.'
            : \sprintf('Sprint #%d is already closed.', $sprintId));
    }
}
