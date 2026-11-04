<?php

namespace App\Domain\Comment\Exception;

/**
 * Thrown when a sprint closing comment (associated with a sprint occurrence, TASK 053) is edited,
 * deleted or given attachments: it belongs to the immutable history of the sprint (TASK 054),
 * not even its author may change it.
 */
final class ClosingCommentImmutableException extends \DomainException
{
    public static function forComment(?int $commentId): self
    {
        return new self(null === $commentId
            ? 'A sprint closing comment cannot be changed.'
            : \sprintf('Comment #%d is a sprint closing comment: it cannot be changed.', $commentId));
    }
}
