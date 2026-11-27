<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when story points are negative or not a finite number (see App\Domain\Task\StoryPoints).
 */
final class InvalidStoryPointsException extends \DomainException
{
    public static function negative(float $storyPoints): self
    {
        return new self(\sprintf('Story points must be a number >= 0, %s given.', self::format($storyPoints)));
    }

    public static function notFinite(float $storyPoints): self
    {
        return new self(\sprintf('Story points must be a finite number >= 0, %s given.', self::format($storyPoints)));
    }

    /**
     * NAN spelled out: since PHP 8.5, coercing NAN to a string raises a warning.
     */
    private static function format(float $storyPoints): string
    {
        return is_nan($storyPoints) ? 'NAN' : (string) $storyPoints;
    }
}
