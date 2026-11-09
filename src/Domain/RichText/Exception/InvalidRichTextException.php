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

    public static function invalidFileIndex(string $field, string $path, int $fileCount): self
    {
        return new self(\sprintf(
            'The %s is not a valid rich text document: "fileIndex" must be an integer from 0 to %d, the index of a file of "files" (at %s).',
            $field,
            max($fileCount - 1, 0),
            $path,
        ));
    }

    public static function fileSharedBetweenDocuments(int $index): self
    {
        return new self(\sprintf('The file at index %d cannot be referenced by both the description and the DoD.', $index));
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
