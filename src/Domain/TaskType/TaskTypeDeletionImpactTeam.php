<?php

namespace App\Domain\TaskType;

use App\Entity\Team;

/**
 * A team concerned by the global deletion of a task type: associated with it and/or having
 * tasks of it (archived team and tasks included).
 */
final readonly class TaskTypeDeletionImpactTeam
{
    public function __construct(
        public Team $team,
        public bool $associated,
        public int $taskCount,
    ) {
    }
}
