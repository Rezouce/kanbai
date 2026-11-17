<?php

namespace App\Domain\Sprint\Exception;

/**
 * Thrown when a selection of the tasks of a sprint contains no task: at least one is required
 * to continue.
 */
final class EmptySprintSelectionException extends \DomainException
{
    public const string CODE = 'empty_sprint_selection';

    public static function create(): self
    {
        return new self('Select at least one Ready for work task: the first task of the backlog is not ready.');
    }

    /** No task submitted to start the sprint. */
    public static function noTask(): self
    {
        return new self('Select at least one task to start the sprint.');
    }
}
