<?php

namespace App\Domain\Attachment;

/**
 * The original name of an uploaded file, as stored for display (files are stored under a
 * random key, never under this name): kept as given, without invalid UTF-8 nor control
 * characters, trimmed, cut to the column length; "file" when nothing is left.
 */
final class AttachmentName
{
    public const int MAX_LENGTH = 255;

    public static function normalize(string $originalName): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', mb_scrub($originalName, 'UTF-8')));

        return '' === $name ? 'file' : mb_substr($name, 0, self::MAX_LENGTH);
    }
}
