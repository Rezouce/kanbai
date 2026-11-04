<?php

namespace App\Dto;

/**
 * JSON representation of a comment (see "Comments" in docs/architecture.md):
 * {"id", "author": {"id", "name", "avatar"}, "content", "attachments": [attachment JSON],
 *  "sprintOccurrence": null or {"id", "sprint": {"id", "number", "name"}} (closing comment, TASK 053),
 *  "createdAt", "updatedAt"}.
 *
 * Built by App\Service\Comment\CommentViewFactory only.
 */
final readonly class CommentView
{
    /**
     * @param array<string, mixed>  $content     TipTap JSON document
     * @param list<AttachmentView>  $attachments in creation order
     * @param array{id: int, sprint: array{id: int, number: int, name: string}}|null $sprintOccurrence
     * @param string                $createdAt   ISO 8601, UTC
     * @param string                $updatedAt   ISO 8601, UTC
     */
    public function __construct(
        public int $id,
        public DeveloperSummaryView $author,
        public array $content,
        public array $attachments,
        public ?array $sprintOccurrence,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }
}
