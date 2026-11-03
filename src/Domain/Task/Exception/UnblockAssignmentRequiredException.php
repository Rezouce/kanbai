<?php

namespace App\Domain\Task\Exception;

use App\Domain\Task\UnblockAssignment;

/**
 * Thrown when a developer who is not assigned to a task unblocks it without a usable assignment
 * choice. getOptions() lists the choices he may send (UnblockAssignment values): replacing the
 * first assignee is only offered when the task has assignees.
 */
final class UnblockAssignmentRequiredException extends \DomainException
{
    /**
     * @param list<string> $options
     */
    private function __construct(string $message, private readonly array $options)
    {
        parent::__construct($message);
    }

    public static function forTask(?int $taskId, bool $hasAssignees): self
    {
        $options = [UnblockAssignment::AssignSelf->value];
        if ($hasAssignees) {
            $options[] = UnblockAssignment::ReplaceFirst->value;
        }

        return new self(null === $taskId
            ? 'Only an assignee can unblock the task.'
            : \sprintf('Only an assignee can unblock task #%d.', $taskId), $options);
    }

    /**
     * @return list<string>
     */
    public function getOptions(): array
    {
        return $this->options;
    }
}
