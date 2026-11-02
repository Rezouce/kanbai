<?php

namespace App\Domain\TaskType;

/**
 * Which tasks are moved to the replacement type when a type is dissociated from a team
 * (TASK 024). Archived tasks are included in both scopes.
 *
 * - All: every task of the team using the type (To do, In progress and Done).
 * - Unfinished: To do and In progress tasks only; Done tasks keep the old type, which may
 *   then no longer be associated with their team.
 */
enum ReassignmentScope: string
{
    case All = 'all';
    case Unfinished = 'unfinished';
}
