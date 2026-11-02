<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when a task title is blank (after trim) or longer than 255 characters.
 */
final class InvalidTaskTitleException extends \DomainException
{
    public static function blank(): self
    {
        return new self('The title of a task cannot be blank.');
    }

    public static function tooLong(int $maxLength): self
    {
        return new self(\sprintf('The title of a task cannot be longer than %d characters.', $maxLength));
    }
}
