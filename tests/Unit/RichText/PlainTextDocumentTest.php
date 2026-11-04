<?php

namespace App\Tests\Unit\RichText;

use App\Domain\RichText\PlainTextDocument;
use PHPUnit\Framework\TestCase;

/**
 * TASK 053: App\Domain\RichText\PlainTextDocument::fromText(string $text): array, the TipTap
 * document of a plain text comment (the story points modification comment of the sprint closing
 * is entered as plain text and stored as a regular App\Entity\Comment).
 *
 * - The text is trimmed, "\r\n" and "\r" count as "\n"; each line is a paragraph, in order.
 * - A non-empty line is {"type": "paragraph", "content": [{"type": "text", "text": <line>}]} (the
 *   line kept as is, inner spaces included); an empty line is {"type": "paragraph"} (no content).
 * - The document is {"type": "doc", "content": [paragraphs]}.
 */
final class PlainTextDocumentTest extends TestCase
{
    public function testSingleLine(): void
    {
        self::assertSame([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Harder than expected']]],
            ],
        ], PlainTextDocument::fromText("  Harder than expected \n"));
    }

    public function testLinesBecomeParagraphs(): void
    {
        self::assertSame([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'First line']]],
                ['type' => 'paragraph'],
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '  indented  line']]],
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Last']]],
            ],
        ], PlainTextDocument::fromText("First line\r\n\r\n  indented  line\rLast"));
    }
}
