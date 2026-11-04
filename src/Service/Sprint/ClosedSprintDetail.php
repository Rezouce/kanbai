<?php

namespace App\Service\Sprint;

use App\Entity\Sprint;

/**
 * A closed sprint with its items, in the order the tasks entered the sprint.
 */
final readonly class ClosedSprintDetail
{
    /**
     * @param list<ClosedSprintItem> $items
     */
    public function __construct(
        public Sprint $sprint,
        public array $items,
    ) {
    }
}
