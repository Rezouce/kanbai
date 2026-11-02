<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PATCH /api/teams/{teamId}/task-types/{taskTypeId}:
 * {"requiredApprovals"?: int >= 0, "storyPointsRequired"?: bool}. An absent (or null) rule
 * is left unchanged.
 *
 * Strictly typed: the JSON serializer does not coerce 1.5, "two" or "yes", so
 * #[MapRequestPayload] rejects them with 422. Deliberately public typed properties rather
 * than a readonly constructor: when a constructor argument has the wrong type, the
 * serializer records the error but still calls the constructor with the raw value, which
 * PHP silently coerces (1.5 -> 1, with a deprecation); a mistyped property is skipped
 * instead. Treat it as immutable.
 */
final class TeamTaskTypeRulesRequest
{
    #[Assert\PositiveOrZero]
    public ?int $requiredApprovals = null;

    public ?bool $storyPointsRequired = null;
}
