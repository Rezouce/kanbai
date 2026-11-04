<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/teams/{id}/active-sprint/closing-validation: {"tasks": [{"taskId",
 * "doneStoryPoints", "remainingStoryPoints"}]}. Strictly typed like SprintStartValidationRequest.
 * Treat it as immutable.
 */
final class SprintClosingValidationRequest
{
    /** @var list<SprintClosingEntryRequest> */
    #[Assert\Valid]
    public array $tasks = [];
}
