<?php

namespace App\Service\Task;

use App\Domain\Task\ApprovalResetRule;
use App\Entity\Task;
use App\Repository\SprintOccurrenceRepository;

/**
 * Single implementation of the approval reset rule: after a change of the content of a task,
 * ALL its approvals are removed iff it is Ready for work (ReadyForWork::isReady) AND in the
 * backlog (not in an active sprint, SprintOccurrenceRepository::isInActiveSprint). Otherwise
 * the approvals are kept.
 *
 * Use cases changing the content of a task call afterContentChange() (TASK 029: deletion or
 * replacement of a direct attachment; TASK 031: title, description, DoD, story points...).
 * Adding a direct attachment, comments and their attachments, project/team/type/assignee
 * changes do not call it (they keep the approvals). The removal goes through the entity
 * collection (orphan removal): the in-memory task reflects it at once and the caller's next
 * flush persists it; nothing is flushed here.
 *
 * The decision itself is App\Domain\Task\ApprovalResetRule. A caller that modifies other things
 * in the same operation (TASK 115: TaskEditing changes the type too) passes the readiness
 * computed BEFORE its changes as $wasReady; otherwise it is evaluated now.
 */
final class ApprovalReset
{
    public function __construct(
        private readonly ReadyForWork $readyForWork,
        private readonly SprintOccurrenceRepository $occurrences,
    ) {
    }

    public function afterContentChange(Task $task, ?bool $wasReady = null): void
    {
        if (0 === $task->countApprovals()) {
            return;
        }

        if (ApprovalResetRule::mustReset(true, $wasReady ?? $this->readyForWork->isReady($task), $this->occurrences->isInActiveSprint($task))) {
            $task->resetApprovals();
        }
    }
}
