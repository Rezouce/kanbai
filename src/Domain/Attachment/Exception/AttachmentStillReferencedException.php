<?php

namespace App\Domain\Attachment\Exception;

/**
 * Thrown when deleting an attachment still referenced by the rich text of its task (TASK 114).
 */
final class AttachmentStillReferencedException extends \DomainException
{
    /**
     * @param list<string> $contexts "description" | "dod" | "comment", distinct, in this order
     */
    private function __construct(string $message, private readonly array $contexts)
    {
        parent::__construct($message);
    }

    /**
     * @param list<string> $contexts
     */
    public static function forAttachment(string $name, array $contexts): self
    {
        return new self(\sprintf(
            'The attachment "%s" is still referenced by: %s. Remove it from the content first.',
            $name,
            implode(', ', array_map(static fn (string $context): string => match ($context) {
                'dod' => 'the DoD',
                'comment' => 'a comment',
                default => 'the description',
            }, $contexts)),
        ), $contexts);
    }

    /**
     * @return list<string>
     */
    public function getContexts(): array
    {
        return $this->contexts;
    }
}
