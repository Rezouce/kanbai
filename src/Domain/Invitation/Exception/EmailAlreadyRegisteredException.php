<?php

namespace App\Domain\Invitation\Exception;

/**
 * Thrown when inviting an email that already belongs to a developer account (active or not).
 */
final class EmailAlreadyRegisteredException extends \DomainException
{
    public static function forEmail(string $email): self
    {
        return new self(\sprintf('A developer account already exists for "%s".', $email));
    }
}
