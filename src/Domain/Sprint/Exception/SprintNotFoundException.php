<?php

namespace App\Domain\Sprint\Exception;

/**
 * Thrown when a sprint is looked up by an id that matches no sprint.
 */
final class SprintNotFoundException extends \DomainException
{
    public static function withId(int $sprintId): self
    {
        return new self(\sprintf('Sprint %d not found.', $sprintId));
    }
}
