<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * An entry of "planned" in SprintPreparationRequest: the planned story points entered for a
 * task (null = empty). Strictly typed (public typed properties, see SprintTaskSelectionRequest).
 * Treat it as immutable.
 */
final class SprintPlannedStoryPointsRequest
{
    #[Assert\NotNull]
    public ?int $taskId = null;

    public ?float $storyPoints = null;
}
