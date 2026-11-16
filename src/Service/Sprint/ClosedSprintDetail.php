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
     * @param list<array{id: int|null, name: string}> $types types at entry of every participation of the sprint (TASK 168), each once, in the order of entry, whatever the filters
     */
    public function __construct(
        public Sprint $sprint,
        public array $items,
        public array $types = [],
    ) {
    }
}
