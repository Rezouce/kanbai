<?php

namespace App\Domain\Invitation\Exception;

/**
 * Thrown when an invitation token is unknown, invalidated (re-invited) or already consumed.
 * The message never contains the token.
 */
final class InvitationNotFoundException extends \DomainException
{
    public static function create(): self
    {
        return new self('Invitation not found or no longer valid.');
    }
}
