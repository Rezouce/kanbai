<?php

namespace App\Dto;

/**
 * JSON representation of a comment (see "Comments" in docs/architecture.md):
 * {"id", "author": {"id", "name", "avatar"}, "content", "attachments": [attachment JSON],
 *  "createdAt", "updatedAt"}.
 *
 * Built by App\Service\Comment\CommentViewFactory only.
 */
final readonly class CommentView
{
    /**
     * @param array<string, mixed>  $content     TipTap JSON document
     * @param list<AttachmentView>  $attachments in creation order
     * @param string                $createdAt   ISO 8601, UTC
     * @param string                $updatedAt   ISO 8601, UTC
     */
    public function __construct(
        public int $id,
        public DeveloperSummaryView $author,
        public array $content,
        public array $attachments,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }
}
