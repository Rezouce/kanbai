<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when a task is blocked without a (non-blank) comment: every blockage must be explained.
 */
final class BlockCommentRequiredException extends \DomainException
{
    public static function forTask(?int $taskId): self
    {
        return new self(null === $taskId
            ? 'A comment is required to block a task.'
            : \sprintf('A comment is required to block task #%d.', $taskId));
    }
}
