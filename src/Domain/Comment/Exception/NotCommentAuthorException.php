<?php

namespace App\Domain\Comment\Exception;

/**
 * Thrown when someone else than the author of a comment tries to edit it, delete it or add
 * attachments to it (not even the task creator may).
 */
final class NotCommentAuthorException extends \DomainException
{
    public static function forComment(?int $commentId): self
    {
        return new self(null === $commentId
            ? 'Only the author of a comment can change it.'
            : \sprintf('Only the author of comment #%d can change it.', $commentId));
    }
}
