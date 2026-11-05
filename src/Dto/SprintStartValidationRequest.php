<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/teams/{id}/sprint-start-validation: {"tasks": [{"taskId", "storyPoints"}],
 * "confirmMissingStoryPoints"}, "tasks" being the selected tasks with their planned story points
 * and "confirmMissingStoryPoints" the confirmation of the missing story points warning
 * (optional, false). Also the body of POST /api/teams/{id}/sprints (the start itself, TASK 050).
 *
 * Strictly typed like SprintTaskSelectionRequest (see there): public typed properties rather
 * than a readonly constructor, so that a string is rejected with 422 instead of being coerced.
 * Treat it as immutable.
 */
final class SprintStartValidationRequest
{
    /** @var list<SprintPlannedStoryPointsRequest> */
    #[Assert\Valid]
    public array $tasks = [];

    public bool $confirmMissingStoryPoints = false;

    /** Only used by the start itself (POST /api/teams/{id}/sprints). */
    public bool $confirmCapacityWarning = false;
}
