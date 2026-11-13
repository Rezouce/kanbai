<?php

namespace App\Domain\Task\Exception;

/**
 * Thrown when approving or withdrawing an approval on an archived task, changing its team or editing it (archiving is
 * definitive), or changing its assignees or attachments, or unblocking it (TASK 118, TASK 147: an archived task is
 * read only, except its comments). Distinct from TaskAlreadyArchivedException. HTTP: 409 {"error"}, plus "code": CODE for TASK 118.
 */
final class ArchivedTaskException extends \DomainException
{
    public const string CODE = 'task_archived';

    public static function forReadOnly(string $taskTitle): self
    {
        return new self(\sprintf('Task "%s" is archived: it is read only.', $taskTitle));
    }

    public static function forTeamChange(string $taskTitle): self
    {
        return new self(\sprintf('Task "%s" is archived: it cannot change team.', $taskTitle));
    }

    public static function forEdit(string $taskTitle): self
    {
        return new self(\sprintf('Task "%s" is archived: it cannot be edited.', $taskTitle));
    }

    public static function forTask(?int $taskId): self
    {
        return new self(null === $taskId
            ? 'The task is archived: its approvals cannot change.'
            : \sprintf('Task #%d is archived: its approvals cannot change.', $taskId));
    }
}
