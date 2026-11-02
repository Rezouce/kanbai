<?php

namespace App\Dto;

/**
 * Optional body of DELETE /api/task-types/{id}: {"replacementTaskTypeId": int} deletes the
 * type after moving all its tasks to the replacement (TASK 025). An absent body, {} or a null
 * id means a plain deletion (TASK 021).
 *
 * Strictly typed like TeamTaskTypeRulesRequest (see there): a public typed property rather
 * than a readonly constructor, so that "abc" or 1.5 is rejected with 422 instead of being
 * coerced. Treat it as immutable.
 */
final class TaskTypeDeletionRequest
{
    public ?int $replacementTaskTypeId = null;
}
