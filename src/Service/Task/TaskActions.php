<?php

namespace App\Service\Task;

use App\Domain\Task\TaskStatus;
use App\Entity\Developer;
use App\Entity\Task;
use App\Repository\SprintOccurrenceRepository;

/**
 * What a developer may do with a task right now (read only), for the task detail. Mirrors the
 * rules enforced by the use cases (TaskEditing, TaskStatusTransition, TaskAssignments,
 * TaskApprovals, TaskBlocking, TaskUnblocking, TaskTeamChange, TaskDeletion); the status
 * transitions come from TaskStatusTransition::targetsFrom().
 */
final class TaskActions
{
    public function __construct(
        private readonly SprintOccurrenceRepository $occurrences,
    ) {
    }

    /**
     * @return array{edit: bool, statusTargets: list<string>, assign: bool, approve: bool, withdrawApproval: bool, block: bool, unblock: bool, changeTeam: bool, delete: bool}
     */
    public function forTask(Task $task, Developer $actor): array
    {
        $activeSprint = $this->occurrences->isInActiveSprint($task);
        $blocked = $task->isBlocked();
        $archived = $task->isArchived();
        $status = $task->getStatus();

        $targets = [];
        if (!$blocked && !(TaskStatus::Done === $status && !$activeSprint)) {
            $targets = array_map(static fn (TaskStatus $target): string => $target->value, TaskStatusTransition::targetsFrom($status));
        }

        return [
            'edit' => !$archived && !$activeSprint,
            'statusTargets' => $targets,
            'assign' => !$blocked && !$archived,
            'approve' => !$archived && $task->getCreator()->getId() !== $actor->getId() && !$task->hasApprovalFrom($actor),
            'withdrawApproval' => !$archived && $task->hasApprovalFrom($actor),
            'block' => !$blocked && $activeSprint && TaskStatus::Done !== $status,
            'unblock' => $blocked,
            'changeTeam' => !$archived && !$activeSprint,
            'delete' => !$archived && TaskStatus::Done !== $status && !$activeSprint,
        ];
    }
}
