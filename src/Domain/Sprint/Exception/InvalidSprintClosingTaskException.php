<?php

namespace App\Domain\Sprint\Exception;

/**
 * Thrown when a task submitted for the sprint closing is not in the active sprint of the team.
 */
final class InvalidSprintClosingTaskException extends \DomainException
{
    public const string CODE = 'task_not_in_sprint';

    public static function notInActiveSprint(int $taskId): self
    {
        return new self(\sprintf('Task %d is not a task of the active sprint.', $taskId));
    }
}
