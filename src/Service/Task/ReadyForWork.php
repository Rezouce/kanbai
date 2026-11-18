<?php

namespace App\Service\Task;

use App\Entity\Developer;
use App\Entity\Task;
use App\Repository\TaskRepository;
use App\Repository\TeamTaskTypeRepository;

/**
 * Single source of truth for the "Ready for work" tag (an automatic tag, neither a status
 * nor a column). Computed on the fly, never stored: a change of the rules of a (team, type)
 * association, an approval, a withdrawal, a blockage or an unblocking applies immediately,
 * without any re-evaluation job.
 *
 * A task is ready for work iff:
 * - it is not blocked, AND
 * - the number of distinct developers who approved it, excluding its creator (approvals of
 *   deactivated developers included), is >= the requiredApprovals of the association of its
 *   type with its team (0: ready as soon as created, unless blocked).
 * A task whose type is not (or no longer) associated with its team is not ready
 * (orchestrator decision: no rule to satisfy means nothing to be ready for).
 *
 * Raw approval rows of the creator (legacy data; Task::approve() refuses them) are never
 * counted. Task::countApprovals() stays the raw count of the collection; countApprovals() and
 * countedApprovers() here are the one counting rule (readyForWork, "approvalCount" and
 * "approvals" of the task JSON).
 *
 * isReady() looks the association up (one query). evaluateMany() serves task lists with a
 * bounded number of queries: one for the approvals of all tasks, one for the associations
 * of all their teams.
 */
final class ReadyForWork
{
    public function __construct(
        private readonly TeamTaskTypeRepository $associations,
        private readonly TaskRepository $tasks,
    ) {
    }

    public function isReady(Task $task): bool
    {
        if ($task->isBlocked()) {
            return false;
        }

        $required = $this->requiredApprovalsFor($task);
        if (null === $required) {
            return false;
        }

        return $this->countApprovals($task) >= $required;
    }

    /**
     * requiredApprovals of the (team, type) association of the task, null when not associated.
     */
    public function requiredApprovalsFor(Task $task): ?int
    {
        return $this->associations->findOneByTeamAndType($task->getTeam(), $task->getType())?->getRequiredApprovals();
    }

    /**
     * Same result as isReady() for each task, keyed by task id.
     *
     * @param list<Task> $tasks
     *
     * @return array<int, bool>
     */
    public function evaluateMany(array $tasks): array
    {
        if ([] === $tasks) {
            return [];
        }

        $this->tasks->initializeApprovals($tasks);

        $teams = [];
        foreach ($tasks as $task) {
            $teams[$task->getTeam()->getId()] = $task->getTeam();
        }

        $required = [];
        foreach ($this->associations->findForTeams(array_values($teams)) as $association) {
            $key = self::ruleKey($association->getTeam()->getId(), $association->getTaskType()->getId());
            $required[$key] = $association->getRequiredApprovals();
        }

        $result = [];
        foreach ($tasks as $task) {
            $key = self::ruleKey($task->getTeam()->getId(), $task->getType()->getId());
            $result[$task->getId()] = !$task->isBlocked()
                && isset($required[$key])
                && $this->countApprovals($task) >= $required[$key];
        }

        return $result;
    }

    /**
     * Number of distinct developers who approved the task, the creator excluded (approvals of
     * deactivated developers included): the one counting rule, shared by the "ready for work"
     * tag and the "approvalCount" of the task JSON.
     */
    public function countApprovals(Task $task): int
    {
        return \count($this->countedApprovers($task));
    }

    /**
     * Distinct developers whose approval counts, in approval order, the creator excluded.
     *
     * @return list<Developer>
     */
    public function countedApprovers(Task $task): array
    {
        $creatorId = $task->getCreator()->getId();
        $approvers = [];
        foreach ($task->getApprovers() as $developer) {
            $id = $developer->getId();
            if ($id !== $creatorId) {
                $approvers[$id] ??= $developer;
            }
        }

        return array_values($approvers);
    }

    private static function ruleKey(?int $teamId, ?int $taskTypeId): string
    {
        return $teamId.':'.$taskTypeId;
    }
}
