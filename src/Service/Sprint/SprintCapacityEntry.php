<?php

namespace App\Service\Sprint;

use App\Entity\Sprint;

/**
 * One closed sprint of the capacity history: its capacity (done story points of the tasks planned
 * at start) and, separately, the done story points of the tasks added during it ("Not planned").
 */
final readonly class SprintCapacityEntry
{
    public function __construct(
        public Sprint $sprint,
        public float $doneStoryPoints,
        public float $notPlannedStoryPoints,
    ) {
    }
}
