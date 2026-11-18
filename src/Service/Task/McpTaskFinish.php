<?php

namespace App\Service\Task;

use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Domain\Task\Exception\BlockedTaskStatusChangeException;
use App\Domain\Task\Exception\InvalidStatusTransitionException;
use App\Domain\Task\Exception\ReopeningOutsideActiveSprintException;
use App\Domain\Task\Exception\TaskFinishRefusedException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Domain\Task\TaskStatus;
use App\Dto\TaskView;
use App\Entity\Developer;
use App\Entity\Task;
use App\Repository\DeveloperRepository;
use App\Repository\TaskRepository;

/**
 * In progress -> Done for the MCP, on behalf of the developer of the token. TaskStatusTransition
 * owns the transition rules (blocking, allowed pairs). The MCP adds two rules: only an In progress
 * task is finished, and the developer must be among its assignees (no auto-assignment). The
 * developer is also checked active under the transition locks, on his row of the database
 * (TASK 200): one deactivated since the authentication of the request finishes nothing.
 */
final readonly class McpTaskFinish
{
    public function __construct(
        private TaskRepository $tasks,
        private TaskStatusTransition $transition,
        private TaskViewFactory $views,
        private DeveloperRepository $developers,
    ) {
    }

    /**
     * Whether finish_task would succeed for the developer, from facts the caller has read:
     * In progress, not blocked, in an active sprint, and the developer is among the assignees
     * (no team condition; get_task availableTools).
     */
    public static function canFinish(Task $task, Developer $developer, bool $inActiveSprint): bool
    {
        return TaskStatus::InProgress === $task->getStatus()
            && !$task->isBlocked()
            && $inActiveSprint
            && \in_array($developer, $task->getAssignees(), true);
    }

    /**
     * @return TaskView|null null when the task does not exist or is archived, including since it was read (checked again under the locks)
     *
     * @throws TaskFinishRefusedException                 not In progress, or not assigned to the developer
     * @throws BlockedTaskStatusChangeException           the task is blocked
     * @throws InvalidStatusTransitionException
     * @throws ReopeningOutsideActiveSprintException
     * @throws InactiveDeveloperException
     */
    public function finish(int $id, Developer $developer): ?TaskView
    {
        $task = $this->tasks->find($id);
        if (null === $task || $task->isArchived()) {
            return null;
        }

        // The checks run under the transition locks, on the reloaded task: archived (or deleted)
        // since the read above means "not found", as for a task archived before the call.
        try {
            $this->transition->transition($task, TaskStatus::Done, $developer, function (Task $locked) use ($developer): void {
                // On the row of the database: the authenticated entity may be stale (TASK 200).
                if (!$this->developers->isActive((int) $developer->getId())) {
                    throw InactiveDeveloperException::forDeveloper($developer->getId());
                }
                if ($locked->isArchived()) {
                    throw TaskNotFoundException::forId($locked->getId());
                }
                if (TaskStatus::InProgress !== $locked->getStatus()) {
                    throw TaskFinishRefusedException::notInProgress($locked->getTitle(), $locked->getStatus());
                }
                if (!\in_array($developer, $locked->getAssignees(), true)) {
                    throw TaskFinishRefusedException::notAssigned($locked->getTitle());
                }
            });
        } catch (TaskNotFoundException) {
            return null;
        }

        return $this->views->create($task);
    }
}
