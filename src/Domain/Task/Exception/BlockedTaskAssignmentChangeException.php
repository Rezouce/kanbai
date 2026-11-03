<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when the assignees of a blocked task would actually change (TASK 043). HTTP: 409 {"error"}.
 * Only the unblocking (TASK 042) may change them, through its own assignment choices.
 */
final class BlockedTaskAssignmentChangeException extends \DomainException
{
    public static function forTask(string $taskTitle): self
    {
        return new self(\sprintf('Task "%s" is blocked: its assignees cannot change until it is unblocked.', $taskTitle));
    }
}
