<?php

namespace App\Domain\RichText;

/**
 * The TipTap document of a plain text: the text is trimmed, each line (\n, \r\n or \r) is a
 * paragraph, an empty line an empty paragraph.
 */
final class PlainTextDocument
{
    private function __construct()
    {
    }

    /**
     * Whether the text has no visible character: null, empty, or only white space (ASCII or Unicode
     * separators) and zero-width characters (U+200B..U+200D, U+2060, U+FEFF).
     */
    public static function isBlank(?string $text): bool
    {
        return null === $text || 1 !== preg_match('/[^\s\p{Z}\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', $text);
    }

    /**
     * @return array{type: 'doc', content: list<array<string, mixed>>}
     */
    public static function fromText(string $text): array
    {
        $paragraphs = [];
        foreach (preg_split('/\r\n|\r|\n/', trim($text)) ?: [] as $line) {
            $paragraphs[] = '' === $line
                ? ['type' => 'paragraph']
                : ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $line]]];
        }

        return ['type' => 'doc', 'content' => $paragraphs];
    }
}
