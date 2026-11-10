<?php

namespace App\Domain\TaskType;

/**
 * What the global deletion of a task type with reassignment affects, shown to warn the user
 * that every task will be moved: the number of tasks using the type (every team and status,
 * archived ones included) and every team associated with it or having tasks of it (archived
 * ones included, ordered by name then id), each with its own task count.
 */
final readonly class TaskTypeDeletionImpact
{
    /**
     * @param list<TaskTypeDeletionImpactTeam> $teams
     */
    public function __construct(
        public int $taskCount,
        public array $teams,
    ) {
    }
}
