<?php

namespace App\Domain\Sprint\Exception;

/**
 * Thrown when the task clicked to bound the selection of a sprint is not in the backlog of the
 * team (unknown, other team, Done or archived).
 */
final class InvalidSprintSelectionBoundException extends \DomainException
{
    public static function notInBacklog(int $taskId): self
    {
        return new self(\sprintf('Task %d is not a selectable task of the team backlog.', $taskId));
    }
}
