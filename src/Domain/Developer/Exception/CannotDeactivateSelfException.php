<?php

namespace App\Domain\Developer\Exception;

/**
 * Thrown when a developer tries to deactivate their own account (orchestrator decision:
 * no self lock-out, another developer must do it).
 */
final class CannotDeactivateSelfException extends \DomainException
{
    public static function create(): self
    {
        return new self('You cannot deactivate your own account.');
    }
}
