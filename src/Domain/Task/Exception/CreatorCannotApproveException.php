<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when the creator of a task tries to approve it: the creator never counts as an approver.
 */
final class CreatorCannotApproveException extends \DomainException
{
    public static function forTask(?int $taskId): self
    {
        return new self(null === $taskId
            ? 'The creator of a task cannot approve it.'
            : \sprintf('The creator of task #%d cannot approve it.', $taskId));
    }
}
