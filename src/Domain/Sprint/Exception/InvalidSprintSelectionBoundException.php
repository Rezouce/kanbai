<?php

namespace App\Domain\Sprint\Exception;

/**
 * Thrown when the task clicked to bound the selection of a sprint is not in the backlog of the
 * team (unknown, other team, Done or archived), or is not Ready for work (not ready, blocked).
 */
final class InvalidSprintSelectionBoundException extends \DomainException
{
    public static function notInBacklog(int $taskId): self
    {
        return new self(\sprintf('Task %d is not a selectable task of the team backlog.', $taskId));
    }

    public static function notReady(int $taskId): self
    {
        return new self(\sprintf('Task %d is not Ready for work: it cannot bound the sprint selection.', $taskId));
    }
}
