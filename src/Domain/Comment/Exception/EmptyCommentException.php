<?php

namespace App\Domain\Comment\Exception;

/**
 * Thrown when a comment would have no content: no non-whitespace text nor image/attachment node.
 */
final class EmptyCommentException extends \DomainException
{
    public static function create(): self
    {
        return new self('A comment cannot be empty.');
    }
}
