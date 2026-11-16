<?php

namespace App\Service\Sprint;

use App\Entity\Sprint;

/** Result of SprintStart::startWithExclusions(): the started sprint and the tasks excluded from it (TASK 163). */
final readonly class SprintStartOutcome
{
    /**
     * @param list<int> $excludedTaskIds the selected tasks left out (missing required story points), backlog order
     */
    public function __construct(
        public Sprint $sprint,
        public array $excludedTaskIds,
    ) {
    }
}
