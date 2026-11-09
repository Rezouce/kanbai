<?php

namespace App\Domain\Attachment;

use App\Domain\Attachment\Exception\InvalidFileDataException;

/**
 * Files sent inline in base64 (MCP): decoded into original name and raw bytes.
 */
final class InlineFiles
{
    /**
     * @param list<array{name: string, data: string}>|null $files
     *
     * @return list<array{name: string, content: string}>
     *
     * @throws InvalidFileDataException
     */
    public static function decode(?array $files): array
    {
        $decoded = [];
        foreach ($files ?? [] as $file) {
            $bytes = base64_decode($file['data'], true);
            if (false === $bytes) {
                throw InvalidFileDataException::forFile($file['name']);
            }
            $decoded[] = ['name' => $file['name'], 'content' => $bytes];
        }

        return $decoded;
    }
}
