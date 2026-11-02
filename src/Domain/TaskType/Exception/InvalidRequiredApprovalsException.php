<?php

namespace App\Domain\TaskType\Exception;

/**
 * Thrown when the number of required approvals is negative.
 */
final class InvalidRequiredApprovalsException extends \DomainException
{
    public static function negative(int $requiredApprovals): self
    {
        return new self(\sprintf('The number of required approvals must be greater than or equal to 0, %d given.', $requiredApprovals));
    }
}
