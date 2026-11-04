<?php

namespace App\Domain\Sprint\Exception;

/**
 * Thrown when the closed sprint consultation is asked for a sprint that is still active.
 */
final class SprintNotClosedException extends \DomainException
{
    public static function withId(int $sprintId): self
    {
        return new self(\sprintf('Sprint %d is still active.', $sprintId));
    }
}
