<?php

namespace App\Service\Task;

use App\Domain\Task\ClosedTaskLockRule;
use App\Domain\Task\TaskDeletionOutcome;
use App\Domain\Task\TaskDeletionRule;
use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Task;
use App\Repository\SprintOccurrenceRepository;

/**
 * What a developer may do with a task right now (read only), for the task detail. Mirrors the
 * rules enforced by the use cases (TaskEditing, TaskStatusTransition, TaskAssignments,
 * TaskApprovals, TaskBlocking, TaskUnblocking, TaskTeamChange, TaskDeletion, TaskAttachments);
 * the status transitions come from TaskStatusTransition::targetsFrom(). The closing lock
 * (ClosedTaskLockRule, TASK 117) freezes edit, changeTeam, approve, withdrawApproval, delete and
 * attachments. The interface relies on these actions only.
 */
final class TaskActions
{
    public function __construct(
        private readonly SprintOccurrenceRepository $occurrences,
    ) {
    }

    /**
     * delete: the outcome of TaskDeletionRule ("archive" | "delete"), false when refused (TASK 175).
     *
     * @return array{edit: bool, statusTargets: list<string>, assign: bool, approve: bool, withdrawApproval: bool, block: bool, unblock: bool, changeTeam: bool, delete: 'archive'|'delete'|false, attachments: bool}
     */
    public function forTask(Task $task, Developer $actor): array
    {
        $activeSprint = $this->occurrences->isInActiveSprint($task);
        $blocked = $task->isBlocked();
        $archived = $task->isArchived();
        $status = $task->getStatus();
        $frozen = ClosedTaskLockRule::isLocked($task, $activeSprint, $this->occurrences->hasTakenPartInAClosedSprint($task));

        $targets = [];
        if (!$blocked && $activeSprint) {
            $targets = array_map(static fn (TaskStatus $target): string => $target->value, TaskStatusTransition::targetsFrom($status, $activeSprint));
        }

        return [
            'edit' => !$archived && !$activeSprint && !$frozen,
            'statusTargets' => $targets,
            'assign' => !$blocked && !$archived,
            'approve' => !$archived && !$frozen && $task->getCreator()->getId() !== $actor->getId() && !$task->hasApprovalFrom($actor),
            'withdrawApproval' => !$archived && !$frozen && $task->hasApprovalFrom($actor),
            'block' => !$blocked && $activeSprint && TaskStatus::Done !== $status,
            'unblock' => $blocked && !$archived,
            'changeTeam' => !$archived && !$activeSprint && !$frozen,
            'delete' => $frozen ? false : match (TaskDeletionRule::outcomeFor($task, $activeSprint, $this->occurrences->hasParticipatedInASprint($task))) {
                TaskDeletionOutcome::Archived => 'archive',
                TaskDeletionOutcome::Deleted => 'delete',
                null => false,
            },
            'attachments' => !$archived && !$activeSprint && !$frozen,
        ];
    }
}
