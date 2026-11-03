<?php

namespace App\Service\Task;

/**
 * Filters of a team backlog. Neither option changes the order of the tasks.
 */
final readonly class BacklogOptions
{
    public function __construct(
        public bool $includeDone = false,
        public bool $includeInActiveSprint = false,
    ) {
    }
}
