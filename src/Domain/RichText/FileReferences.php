<?php

namespace App\Domain\RichText;

use App\Domain\RichText\Exception\InvalidRichTextException;

/**
 * References by index to inline files (MCP, TASK 105): an "image" or "attachment" node of a rich
 * text document may carry the attribute "fileIndex", the 0-based index of a file sent along with
 * the document. Once the files are stored, the reference is rewritten as the "attachmentId" the
 * interface uses ("fileIndex" removed, the other attributes kept). Pure: the final document is
 * checked afterwards by RichTextValidator.
 */
final class FileReferences
{
    private const array NODE_TYPES = ['image', 'attachment'];

    /**
     * @param array<mixed> $document
     *
     * @return list<int> the distinct referenced indexes, in order of appearance
     *
     * @throws InvalidRichTextException a "fileIndex" that is not an integer in [0, $fileCount)
     */
    public static function collect(array $document, string $field, int $fileCount): array
    {
        $indexes = [];
        self::walk($document, 'root', static function (array $node, string $path) use ($field, $fileCount, &$indexes): array {
            if (\array_key_exists('fileIndex', $node['attrs'])) {
                $index = $node['attrs']['fileIndex'];
                if (!\is_int($index) || $index < 0 || $index >= $fileCount) {
                    throw InvalidRichTextException::invalidFileIndex($field, $path, $fileCount);
                }
                $indexes[$index] = $index;
            }

            return $node;
        });

        return array_values($indexes);
    }

    /**
     * @param array<mixed>   $document
     * @param array<int,int> $attachmentIds attachment id by file index
     *
     * @return array<mixed>
     */
    public static function rewrite(array $document, array $attachmentIds): array
    {
        return self::walk($document, 'root', static function (array $node) use ($attachmentIds): array {
            if (\array_key_exists('fileIndex', $node['attrs'])) {
                $index = $node['attrs']['fileIndex'];
                if (\is_int($index) && isset($attachmentIds[$index])) {
                    unset($node['attrs']['fileIndex']);
                    $node['attrs']['attachmentId'] = $attachmentIds[$index];
                }
            }

            return $node;
        });
    }

    /**
     * Whether an image / attachment node of the document references the attachment (TASK 114).
     *
     * @param array<mixed>|null $document
     */
    public static function referencesAttachment(?array $document, int $attachmentId): bool
    {
        if (null === $document) {
            return false;
        }
        $found = false;
        self::walk($document, 'root', static function (array $node) use ($attachmentId, &$found): array {
            if (($node['attrs']['attachmentId'] ?? null) === $attachmentId) {
                $found = true;
            }

            return $node;
        });

        return $found;
    }

    /**
     * Rewrites the "attachmentId" of the nodes referencing $from to $to; nothing else changes.
     *
     * @param array<mixed> $document
     *
     * @return array<mixed>
     */
    public static function replaceAttachmentId(array $document, int $from, int $to): array
    {
        return self::walk($document, 'root', static function (array $node) use ($from, $to): array {
            if (($node['attrs']['attachmentId'] ?? null) === $from) {
                $node['attrs']['attachmentId'] = $to;
            }

            return $node;
        });
    }

    /**
     * Applies $visit to every image / attachment node having array attrs; returns the new tree.
     * Malformed parts are left as they are (RichTextValidator refuses them).
     *
     * @param array<mixed>                                  $node
     * @param \Closure(array<mixed>, string): array<mixed> $visit
     *
     * @return array<mixed>
     */
    private static function walk(array $node, string $path, \Closure $visit): array
    {
        if (\in_array($node['type'] ?? null, self::NODE_TYPES, true) && \is_array($node['attrs'] ?? null)) {
            $node = $visit($node, $path);
        }

        if (\is_array($node['content'] ?? null) && array_is_list($node['content'])) {
            foreach ($node['content'] as $index => $child) {
                if (\is_array($child)) {
                    $node['content'][$index] = self::walk($child, $path.'.content['.$index.']', $visit);
                }
            }
        }

        return $node;
    }
}
