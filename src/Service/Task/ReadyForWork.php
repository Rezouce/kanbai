<?php

namespace App\Service\Task;

use App\Entity\Task;
use App\Repository\TeamTaskTypeRepository;

/**
 * Single source of truth for the "Ready for work" tag (an automatic tag, neither a status
 * nor a column). Computed on the fly, never stored: a change of the rules of a (team, type)
 * association, an approval, a withdrawal, a blockage or an unblocking applies immediately,
 * without any re-evaluation job.
 *
 * A task is ready for work iff:
 * - it is not blocked, AND
 * - Task::countApprovals() (one approval per developer, never the creator, approvals of
 *   deactivated developers included) >= the requiredApprovals of the association of its
 *   type with its team (0: ready as soon as created, unless blocked).
 * A task whose type is not (or no longer) associated with its team is not ready
 * (orchestrator decision: no rule to satisfy means nothing to be ready for).
 *
 * TASK 037 completes this computation; the API and MCP must reuse this service rather than
 * re-implement the rule. Each call looks the association up (one query): a batch variant
 * taking the associations of a team (TeamTaskTypeRepository::findForTeam()) can be added
 * for task lists.
 */
final class ReadyForWork
{
    public function __construct(
        private readonly TeamTaskTypeRepository $associations,
    ) {
    }

    public function isReady(Task $task): bool
    {
        if ($task->isBlocked()) {
            return false;
        }

        $association = $this->associations->findOneByTeamAndType($task->getTeam(), $task->getType());
        if (null === $association) {
            return false;
        }

        return $task->countApprovals() >= $association->getRequiredApprovals();
    }
}
