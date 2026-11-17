<?php

namespace App\Domain\Sprint\Exception;

/**
 * Thrown when the tasks submitted to start a sprint are no longer the selection of the current
 * team backlog (TASK 164): not the tasks from the top down to the last submitted one, none skipped.
 */
final class SprintSelectionChangedException extends \DomainException
{
    public const string CODE = 'sprint_selection_changed';

    public static function create(): self
    {
        return new self('The selected tasks are no longer the top of the team backlog down to the last one (a task was skipped or the backlog changed): select the tasks again.');
    }
}
