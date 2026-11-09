<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when a frozen task (Done, having taken part in a closed sprint, not in an active sprint)
 * is the target of an edit of its title, description, DoD, story points, project, team, type,
 * attachments or approvals (TASK 117). HTTP: 409 {"error", "code": "task_locked_after_closing"}.
 */
final class TaskLockedAfterClosingException extends \DomainException
{
    public const CODE = 'task_locked_after_closing';

    public static function forTask(string $taskTitle): self
    {
        return new self(\sprintf('Task "%s" is Done in a closed sprint: it is frozen and can no longer be modified.', $taskTitle));
    }
}
