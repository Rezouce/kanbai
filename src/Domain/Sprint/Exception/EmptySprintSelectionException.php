<?php

namespace App\Domain\Sprint\Exception;

/**
 * Thrown when a selection of the tasks of a sprint contains no task: at least one is required
 * to continue.
 */
final class EmptySprintSelectionException extends \DomainException
{
    public static function create(): self
    {
        return new self('Select at least one Ready for work task: the first task of the backlog is not ready.');
    }
}
