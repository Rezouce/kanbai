<?php

namespace App\Dto;

/**
 * Body of DELETE /api/task-types/{id}: {"confirmed": true, "replacementTaskTypeId"?: int}.
 * "confirmed" must be the boolean true (anything else, or an absent body, is refused with 422,
 * after the business refusals). {"replacementTaskTypeId": int} deletes the type after moving
 * all its tasks to the replacement (TASK 025); an absent or null id means a plain deletion
 * (TASK 021).
 *
 * Strictly typed like TeamTaskTypeRulesRequest (see there): a public typed property rather
 * than a readonly constructor, so that "abc" or 1.5 is rejected with 422 instead of being
 * coerced. Treat it as immutable.
 */
final class TaskTypeDeletionRequest
{
    public ?int $replacementTaskTypeId = null;

    /** Untyped on purpose: the strict check (=== true) is done last, see TaskDeletionRequest. */
    public mixed $confirmed = null;
}
