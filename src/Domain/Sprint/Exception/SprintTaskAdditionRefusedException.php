<?php

namespace App\Domain\Sprint\Exception;

use App\Domain\Sprint\SprintTaskAdditionViolation;

/**
 * Thrown when a task cannot be added to an active sprint (App\Domain\Sprint\SprintTaskAdditionRule).
 */
final class SprintTaskAdditionRefusedException extends \DomainException
{
    private function __construct(string $message, public readonly SprintTaskAdditionViolation $violation)
    {
        parent::__construct($message);
    }

    public static function create(int $taskId, SprintTaskAdditionViolation $violation): self
    {
        return new self(match ($violation) {
            SprintTaskAdditionViolation::AlreadyInSprint => \sprintf('Task %d is already in the active sprint.', $taskId),
            SprintTaskAdditionViolation::Blocked => \sprintf('Task %d is blocked: it cannot be added to the sprint.', $taskId),
            SprintTaskAdditionViolation::NotReadyForWork => \sprintf('Task %d is not Ready for work.', $taskId),
            SprintTaskAdditionViolation::MissingRequiredStoryPoints => \sprintf('Task %d needs story points to enter a sprint.', $taskId),
        }, $violation);
    }
}
