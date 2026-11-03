<?php

namespace App\Domain\Attachment\Exception;

/**
 * Thrown when a file is added (or replaced) without the confirmation that its content is
 * anonymized: the UI asks for it before every upload, nothing is stored without it.
 */
final class AnonymizationNotConfirmedException extends \DomainException
{
    public static function create(): self
    {
        return new self('Confirm that the content of the file is anonymized before adding it.');
    }
}
