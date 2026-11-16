<?php

namespace App\Tests\Unit\RichText;

use App\Domain\RichText\PlainTextDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TASK 172: App\Domain\RichText\PlainTextDocument::isBlank(?string $text): bool, the single "non-empty
 * text" rule (DoD of create_task, text nodes of a comment, story points modification comment of the
 * sprint closing).
 *
 * Blank: null, empty, or only white space in the Unicode sense (ASCII white space, separators of
 * category Z such as U+00A0, U+2003, U+202F, U+3000) and zero-width characters (U+200B, U+200C,
 * U+200D, U+2060, U+FEFF).
 */
final class PlainTextBlanknessTest extends TestCase
{
    /**
     * @return iterable<string, array{?string}>
     */
    public static function blankTexts(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'ascii white space' => [" \t\n\r "];
        yield 'non-breaking spaces' => ["\u{00A0}\u{00A0}"];
        yield 'unicode separators' => ["\u{2003}\u{202F}\u{3000}\u{2028}"];
        yield 'zero-width characters' => ["\u{200B}\u{200C}\u{200D}\u{2060}\u{FEFF}"];
        yield 'mixed' => [" \u{00A0}\n\u{200B} "];
    }

    #[DataProvider('blankTexts')]
    public function testBlank(?string $text): void
    {
        self::assertTrue(PlainTextDocument::isBlank($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonBlankTexts(): iterable
    {
        yield 'a letter' => ['a'];
        yield 'a letter between non-breaking spaces' => ["\u{00A0}x\u{00A0}"];
        yield 'a digit after a zero-width space' => ["\u{200B}0"];
        yield 'an emoji' => ["\u{1F600}"];
        yield 'punctuation' => ['.'];
    }

    #[DataProvider('nonBlankTexts')]
    public function testNotBlank(string $text): void
    {
        self::assertFalse(PlainTextDocument::isBlank($text));
    }
}
