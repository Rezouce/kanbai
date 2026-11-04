<?php

namespace App\Service\Sprint;

use App\Domain\Sprint\SprintClosingViolation;
use App\Entity\SprintOccurrence;

/** A task of the sprint checked at its closing (SprintClosingPreparation::validate()). */
final readonly class SprintClosingValidationItem
{
    /**
     * @param list<SprintClosingViolation> $violations
     */
    public function __construct(
        public SprintOccurrence $occurrence,
        public ?float $doneStoryPoints,
        public ?float $remainingStoryPoints,
        public ?float $revisedTotalStoryPoints,
        public array $violations,
    ) {
    }
}
