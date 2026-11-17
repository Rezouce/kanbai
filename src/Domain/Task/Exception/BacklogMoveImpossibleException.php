<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when a backlog move would require changing the rank of a task in an active sprint
 * (TASK 093): the moved task must land between two such tasks with no free position.
 * HTTP: 409 {"error"}. Nothing is changed.
 */
final class BacklogMoveImpossibleException extends \DomainException
{
    public const string CODE = 'backlog_move_impossible';

    public static function betweenActiveSprintTasks(): self
    {
        return new self('This task cannot be placed there: it would sit between two tasks of the active sprint, whose rank is fixed.');
    }
}
