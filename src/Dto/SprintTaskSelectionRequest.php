<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/teams/{id}/sprint-selection: {"boundTaskId"}, the task clicked in the
 * backlog. The selection rule is App\Service\Sprint\SprintTaskSelection.
 *
 * Strictly typed like TaskTeamChangeRequest (see there): a public typed property rather than a
 * readonly constructor, so that a string id is rejected with 422 instead of being coerced.
 * Treat it as immutable.
 */
final class SprintTaskSelectionRequest
{
    #[Assert\NotNull]
    public ?int $boundTaskId = null;
}
