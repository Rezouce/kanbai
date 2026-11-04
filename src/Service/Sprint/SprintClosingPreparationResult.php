<?php

namespace App\Service\Sprint;

use App\Entity\Sprint;
use App\Entity\SprintOccurrence;

/** The active sprint of a team and its occurrences, in the order the tasks entered it. */
final readonly class SprintClosingPreparationResult
{
    /**
     * @param list<SprintOccurrence> $occurrences
     */
    public function __construct(
        public Sprint $sprint,
        public array $occurrences,
    ) {
    }
}
