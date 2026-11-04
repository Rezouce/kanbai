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
