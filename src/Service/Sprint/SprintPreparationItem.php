<?php

namespace App\Service\Sprint;

use App\Domain\Sprint\PlannedStoryPointsViolation;
use App\Entity\Task;

/** A selected task in the preparation step of a sprint, with its planned story points checked. */
final readonly class SprintPreparationItem
{
    public function __construct(
        public Task $task,
        public ?float $estimatedStoryPoints,
        public ?float $plannedStoryPoints,
        public bool $storyPointsRequired,
        public ?PlannedStoryPointsViolation $violation,
    ) {
    }
}
