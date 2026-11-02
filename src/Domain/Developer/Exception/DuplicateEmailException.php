<?php

namespace App\Domain\Developer\Exception;

/**
 * Thrown when an account is created with an email already used by another developer.
 */
final class DuplicateEmailException extends \DomainException
{
    public static function forEmail(string $email, ?\Throwable $previous = null): self
    {
        return new self(\sprintf('A developer account already exists for "%s".', $email), 0, $previous);
    }
}
