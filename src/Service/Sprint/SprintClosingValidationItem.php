<?php

namespace App\Service\Sprint;

use App\Domain\Sprint\SprintClosingViolation;
use App\Entity\SprintOccurrence;

/**
 * A task of the sprint checked at its closing (SprintClosingPreparation::validate()).
 * $storyPointsModified: the revised total differs from the initial total of the occurrence;
 * $comment: the comment entered, trimmed (null when empty or blank).
 */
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
        public bool $storyPointsModified = false,
        public ?string $comment = null,
    ) {
    }
}
