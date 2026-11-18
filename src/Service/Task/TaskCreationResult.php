<?php

namespace App\Service\Task;

use App\Entity\Task;

/**
 * Outcome of TaskCreation::createWithOutcome(): the created task and whether this creation also
 * created its project (TASK 197).
 */
final readonly class TaskCreationResult
{
    public function __construct(
        public Task $task,
        public bool $projectCreated,
    ) {
    }
}
