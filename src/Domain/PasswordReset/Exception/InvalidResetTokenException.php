<?php

namespace App\Domain\PasswordReset\Exception;

/**
 * Thrown when a password reset token is unknown, used, invalidated (newer request) or
 * expired, or its developer is deactivated. The message never contains the token.
 */
final class InvalidResetTokenException extends \DomainException
{
    public static function create(): self
    {
        return new self('Password reset link not found or no longer valid.');
    }
}
