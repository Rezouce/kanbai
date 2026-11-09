<?php

namespace App\Dto;

/**
 * Body of DELETE /api/tasks/{id}: {"confirmed": true, "comment"?: string}. "confirmed" must be
 * the boolean true (anything else, or absent, is refused with 422, after the business refusals).
 * The comment is mandatory (non-blank) when the task is archived (it has taken part in a
 * sprint), ignored for a physical deletion; an absent body or {} means no comment, unconfirmed.
 *
 * Strictly typed like TeamTaskTypeRulesRequest (see there): public typed properties rather
 * than a readonly constructor, so that a non-string comment is rejected with 422 instead of
 * being coerced. "confirmed" is untyped on purpose: the strict check (=== true) is done by the
 * controller, last, so that business refusals keep their own status. Treat it as immutable.
 */
final class TaskDeletionRequest
{
    public ?string $comment = null;

    public mixed $confirmed = null;
}
