<?php

namespace App\Domain\TaskType;

use App\Entity\Team;

/**
 * What the global deletion of a task type with reassignment affects, shown to warn the user
 * that every task will be moved: the number of tasks using the type (every team and status,
 * archived ones included) and the teams associated with it (archived ones included, ordered
 * by name then id).
 */
final readonly class TaskTypeDeletionImpact
{
    /**
     * @param list<Team> $teams
     */
    public function __construct(
        public int $taskCount,
        public array $teams,
    ) {
    }
}
