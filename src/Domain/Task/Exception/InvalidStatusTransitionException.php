<?php

namespace App\Domain\Task\Exception;

use App\Domain\Task\TaskStatus;

/**
 * Thrown when the requested status change is not an allowed transition (TASK 040), including a
 * status to itself and To do -> Done. HTTP: 409 {"error"}.
 */
final class InvalidStatusTransitionException extends \DomainException
{
    public const string CODE = 'invalid_status_transition';

    public static function between(string $taskTitle, TaskStatus $from, TaskStatus $to): self
    {
        return new self(\sprintf('Task "%s" cannot move from %s to %s.', $taskTitle, $from->value, $to->value));
    }
}
