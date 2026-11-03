<?php

namespace App\Dto;

/**
 * JSON representation of an attachment (see "Attachments" in docs/architecture.md):
 * {"id", "originalName", "mimeType", "size", "context", "uploadedBy": {"id", "name", "avatar"},
 *  "createdAt", "url"}. Never the storage key.
 *
 * Built by App\Service\Attachment\AttachmentViewFactory only.
 */
final readonly class AttachmentView
{
    /**
     * @param string $mimeType  detected from the content
     * @param int    $size      bytes
     * @param string $context   App\Domain\Attachment\AttachmentContext value
     * @param string $createdAt ISO 8601, UTC
     * @param string $url       download URL (/api/attachments/{id})
     */
    public function __construct(
        public int $id,
        public string $originalName,
        public string $mimeType,
        public int $size,
        public string $context,
        public DeveloperSummaryView $uploadedBy,
        public string $createdAt,
        public string $url,
    ) {
    }
}
