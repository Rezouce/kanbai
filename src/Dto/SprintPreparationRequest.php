<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/teams/{id}/sprint-preparation: {"boundTaskId", "planned": [{"taskId",
 * "storyPoints"}]}, "planned" being the values already entered (optional).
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
}
