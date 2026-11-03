<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/tasks/{id}/team: {"teamId", "typeId"?}. typeId absent or null keeps the
 * current type (when it is associated with the new team). The domain rules are checked by
 * App\Service\Task\TaskTeamChange.
 *
 * Strictly typed like TaskCreationRequest (see there): public typed properties rather than a
 * readonly constructor, so that a string id is rejected with 422 instead of being coerced.
 * Treat it as immutable.
 */
final class TaskTeamChangeRequest
{
    #[Assert\NotNull]
    public ?int $teamId = null;

    public ?int $typeId = null;
}
