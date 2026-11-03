<?php

namespace App\Domain\Task;

/**
 * Result of App\Service\Task\TaskDeletion::delete(): a task that has taken part in a sprint is
 * archived (kept for the sprint history), any other one is physically deleted.
 */
enum TaskDeletionOutcome
{
    case Archived;
    case Deleted;
}
