<?php

namespace App\Domain\RichText\Exception;

/**
 * Thrown by App\Service\RichText\RichTextValidator when a rich text document (TipTap JSON)
 * is malformed, uses a node/mark outside the whitelist, has an unsafe link, or references an
 * attachment that does not belong to the same task / context (/ comment).
 */
final class InvalidRichTextException extends \DomainException
{
    public static function emptyRequired(string $field): self
    {
        return new self(sprintf('The %s is required and cannot be empty.', $field));
    }

    public static function invalid(string $field, string $path, string $reason): self
    {
        return new self(\sprintf('The %s is not a valid rich text document: %s (at %s).', $field, $reason, $path));
    }

    /**
     * @param list<int> $attachmentIds
     */
    public static function foreignAttachments(string $field, array $attachmentIds): self
    {
        return new self(\sprintf(
            'The %s references attachments that do not belong to it: %s.',
            $field,
            implode(', ', $attachmentIds),
        ));
    }
}
