<?php

namespace App\Service\Task;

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
 */
final class ApprovalReset
{
    public function __construct(
        private readonly ReadyForWork $readyForWork,
        private readonly SprintOccurrenceRepository $occurrences,
    ) {
    }

    public function afterContentChange(Task $task): void
    {
        if (0 === $task->countApprovals() || !$this->readyForWork->isReady($task) || $this->occurrences->isInActiveSprint($task)) {
            return;
        }

        $task->resetApprovals();
    }
}
