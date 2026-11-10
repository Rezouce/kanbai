<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when an edit carries the version the client read (TASK 136) and the task changed since.
 * HTTP: 409 {"error", "code": CODE}.
 */
final class TaskVersionConflictException extends \DomainException
{
    public const string CODE = 'task_version_conflict';

    public static function forTask(string $taskTitle, int $expected, int $current): self
    {
        return new self(\sprintf('Task "%s" was modified since you read it (version %d, current version %d): reload it and retry.', $taskTitle, $expected, $current));
    }
}
