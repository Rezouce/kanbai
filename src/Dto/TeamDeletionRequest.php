<?php

namespace App\Dto;

/**
 * Body of DELETE /api/teams/{id}: {"confirmed": true}. "confirmed" must be the boolean true
 * (anything else, or an absent body, is refused with 422, after the business refusals).
 *
 * "confirmed" is untyped on purpose: the strict check (=== true) is done by the controller,
 * last, so that business refusals keep their own status (see TaskDeletionRequest). Treat it
 * as immutable.
 */
final class TeamDeletionRequest
{
    public mixed $confirmed = null;
}
