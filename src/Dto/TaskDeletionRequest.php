<?php

namespace App\Dto;

/**
 * Optional body of DELETE /api/tasks/{id}: {"comment": string}. Mandatory (non-blank) when the
 * task is archived (it has taken part in a sprint), ignored for a physical deletion; an absent
 * body or {} means no comment.
 *
 * Strictly typed like TeamTaskTypeRulesRequest (see there): a public typed property rather
 * than a readonly constructor, so that a non-string comment is rejected with 422 instead of
 * being coerced. Treat it as immutable.
 */
final class TaskDeletionRequest
{
    public ?string $comment = null;
}
