<?php

namespace App\Dto;

/**
 * Body of POST /api/tasks/{id}/comments and PATCH /api/comments/{id}: {"content"}, a TipTap
 * JSON document. Any other field is not mapped, hence ignored. A missing or null content is
 * refused by the controller, the document rules by App\Service\Comment\Comments.
 *
 * Strictly typed like TaskUpdateRequest (see there): a public typed property rather than a
 * readonly constructor, so that a string content is rejected with 422 instead of being
 * coerced. Treat it as immutable.
 */
final class CommentRequest
{
    /** @var array<string, mixed>|null TipTap JSON document */
    public ?array $content = null;
}
