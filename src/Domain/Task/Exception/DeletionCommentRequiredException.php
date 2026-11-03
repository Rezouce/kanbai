<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when deleting, without a comment (null or blank), a task that has taken part in a
 * sprint: such a task is archived and the comment is kept in its history. HTTP: 422 {"error"}.
 */
final class DeletionCommentRequiredException extends \DomainException
{
    public static function forTask(string $taskTitle): self
    {
        return new self(\sprintf('Task "%s" has taken part in a sprint: it is archived, and a comment is required.', $taskTitle));
    }
}
