<?php

namespace App\Dto;

use App\Domain\Attachment\AttachmentContext;
use App\Domain\Attachment\Exception\InvalidAttachmentContextException;

/**
 * Form fields of POST /api/tasks/{id}/attachments and POST /api/attachments/{id}/replace
 * (multipart/form-data, the file being a separate argument):
 * - "anonymized": the UI confirmation that the content is anonymized, "1" or "true" only;
 * - "context": task (default) | description | dod, upload only (a replacement keeps the
 *   context of the replaced attachment).
 * Interpreted here rather than validated, so every refusal is a domain 422 {"error"}.
 */
final readonly class AttachmentUploadRequest
{
    public function __construct(
        public string $anonymized = '',
        public string $context = '',
    ) {
    }

    public function isAnonymized(): bool
    {
        return \in_array($this->anonymized, ['1', 'true'], true);
    }

    /**
     * @throws InvalidAttachmentContextException for an unknown context
     */
    public function context(): AttachmentContext
    {
        if ('' === $this->context) {
            return AttachmentContext::Task;
        }

        return AttachmentContext::tryFrom($this->context) ?? throw InvalidAttachmentContextException::forContext($this->context);
    }
}
