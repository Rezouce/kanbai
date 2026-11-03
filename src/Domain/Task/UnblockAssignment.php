<?php

namespace App\Domain\Task;

/**
 * Assignment chosen by a developer who unblocks a task he is not assigned to (TASK 042).
 *
 * - AssignSelf: he is appended to the assignees.
 * - ReplaceFirst: he replaces the first assignee (the others are kept, in order).
 */
enum UnblockAssignment: string
{
    case AssignSelf = 'self';
    case ReplaceFirst = 'replace_first';
}
