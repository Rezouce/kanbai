<?php

namespace App\Domain\Task;

/**
 * Workflow status of a task, in workflow order. Stored as its string value.
 *
 * Being blocked is not a status: it is a separate flag on the task.
 */
enum TaskStatus: string
{
    case ToDo = 'todo';
    case InProgress = 'in_progress';
    case Done = 'done';
}
