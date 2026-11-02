<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when story points are negative (or not a finite number).
 */
final class InvalidStoryPointsException extends \DomainException
{
    public static function negative(float $storyPoints): self
    {
        return new self(\sprintf('Story points must be a number >= 0, %s given.', $storyPoints));
    }
}
