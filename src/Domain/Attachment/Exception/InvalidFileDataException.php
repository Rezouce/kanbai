<?php

namespace App\Domain\Attachment\Exception;

/**
 * Thrown when the data of a file sent inline (MCP) is not valid base64.
 */
final class InvalidFileDataException extends \DomainException
{
    public static function forFile(string $name): self
    {
        return new self(sprintf('The data of the file "%s" is not valid base64.', $name));
    }
}
