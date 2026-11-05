<?php

namespace App\Domain\RichText;

/**
 * Plain text of a TipTap document: the `text` nodes, one line per top-level block (same rule as
 * frontend/src/components/richtext/plainText.ts).
 */
final class PlainTextExtractor
{
    private function __construct()
    {
    }

    public static function fromDocument(mixed $node): string
    {
        if (!\is_array($node)) {
            return '';
        }
        if (isset($node['text']) && \is_string($node['text'])) {
            return $node['text'];
        }
        $children = isset($node['content']) && \is_array($node['content']) ? $node['content'] : [];

        return implode('doc' === ($node['type'] ?? null) ? "\n" : '', array_map(self::fromDocument(...), $children));
    }
}
