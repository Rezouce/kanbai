<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/teams/{id}/sprint-preparation: {"boundTaskId", "planned": [{"taskId",
 * "storyPoints"}], "confirmCapacityWarning"}, "planned" being the values already entered
 * (optional) and "confirmCapacityWarning" the confirmation of the capacity warning (optional, false).
 *
 * Strictly typed like SprintTaskSelectionRequest (see there): public typed properties rather
 * than a readonly constructor, so that a string is rejected with 422 instead of being coerced.
 * Treat it as immutable.
 */
final class SprintPreparationRequest
{
    #[Assert\NotNull]
    public ?int $boundTaskId = null;

    /** @var list<SprintPlannedStoryPointsRequest> */
    #[Assert\Valid]
    public array $planned = [];

    /** The user confirmed the capacity warning (TASK 048). */
    public bool $confirmCapacityWarning = false;
}
