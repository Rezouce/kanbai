<?php

namespace App\Domain\Attachment\Exception;

/**
 * Thrown when deleting or replacing a comment attachment directly: it changes with its
 * comment (edit or delete the comment instead).
 */
final class CommentAttachmentNotEditableException extends \DomainException
{
    public static function forAttachment(?int $attachmentId): self
    {
        return new self(null === $attachmentId
            ? 'A comment attachment changes with its comment: edit or delete the comment instead.'
            : \sprintf('Attachment #%d belongs to a comment: edit or delete the comment instead.', $attachmentId));
    }
}
