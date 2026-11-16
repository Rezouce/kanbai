<?php

namespace App\Domain;

/**
 * Thrown when a definitive operation (task deletion or archiving, sprint closing, team deletion, task type deletion) is requested
 * without the explicit confirmation flag {"confirmed": true}. Checked after every business
 * refusal, before anything is written. HTTP: 422 {"error"}.
 */
final class ConfirmationRequiredException extends \DomainException
{
    public static function for(string $operation): self
    {
        return new self(\sprintf('Explicit confirmation is required to %s: send "confirmed": true.', $operation));
    }
}
