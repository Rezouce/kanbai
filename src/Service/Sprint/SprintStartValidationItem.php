<?php

namespace App\Service\Sprint;

use App\Domain\Sprint\PlannedStoryPointsViolation;
use App\Domain\Sprint\SprintStartRule;
use App\Domain\Sprint\SprintStartViolation;
use App\Entity\Task;

/** A selected task checked at the start of a sprint (SprintStartValidation). */
final readonly class SprintStartValidationItem
{
    public function __construct(
        public Task $task,
        public ?float $estimatedStoryPoints,
        public ?float $plannedStoryPoints,
        public bool $storyPointsRequired,
        public bool $readyForWork,
        public bool $missingStoryPoints,
        public ?SprintStartViolation $violation,
        public ?PlannedStoryPointsViolation $plannedViolation,
    ) {
    }

    /** Without story points while the rules allow it (SprintStartRule::warnsMissingStoryPoints()). */
    public function warnsMissingStoryPoints(): bool
    {
        return SprintStartRule::warnsMissingStoryPoints($this->estimatedStoryPoints, $this->plannedStoryPoints, $this->storyPointsRequired);
    }
}
