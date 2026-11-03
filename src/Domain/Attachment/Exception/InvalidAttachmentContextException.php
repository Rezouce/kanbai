<?php

namespace App\Domain\Attachment\Exception;

use App\Domain\Attachment\AttachmentContext;

/**
 * Thrown when a task attachment is added with a context other than task, description or
 * dod (comment attachments are added through their comment).
 */
final class InvalidAttachmentContextException extends \DomainException
{
    public static function forContext(AttachmentContext|string $context): self
    {
        $value = $context instanceof AttachmentContext ? $context->value : $context;

        return new self(AttachmentContext::Comment->value === $value
            ? 'Comment attachments are added through their comment.'
            : \sprintf('Unknown attachment context "%s" (expected task, description or dod).', $value));
    }
}
