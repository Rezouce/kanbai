<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * An entry of "tasks" in SprintClosingValidationRequest: the done and remaining story points
 * and the optional comment entered for a task (null = empty). Strictly typed (public typed properties, see
 * SprintTaskSelectionRequest). Treat it as immutable.
 */
final class SprintClosingEntryRequest
{
    #[Assert\NotNull]
    public ?int $taskId = null;

    public ?float $doneStoryPoints = null;

    public ?float $remainingStoryPoints = null;

    /** Plain text comment of a story points modification (null = none). */
    public ?string $comment = null;
}
