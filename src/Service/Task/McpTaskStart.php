<?php

namespace App\Service\Task;

use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Domain\Task\Exception\BlockedTaskStatusChangeException;
use App\Domain\Task\Exception\InvalidStatusTransitionException;
use App\Domain\Task\Exception\ReopeningOutsideActiveSprintException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Domain\Task\Exception\TaskStartRefusedException;
use App\Domain\Task\TaskStatus;
use App\Dto\TaskView;
use App\Entity\Developer;
use App\Entity\Task;
use App\Repository\TaskRepository;

/**
 * To do -> In progress for the MCP, on behalf of the developer of the token. TaskStatusTransition
 * owns the transition rules (blocking, allowed pairs, auto-assignment of an unassigned task). The
 * MCP adds two rules: only a To do task is started, and a task assigned to developers among whom
 * the developer is not is refused (the assignees are never modified when the developer is among them).
 */
final readonly class McpTaskStart
{
    public function __construct(
        private TaskRepository $tasks,
        private TaskStatusTransition $transition,
        private TaskViewFactory $views,
    ) {
    }

    /**
     * @return TaskView|null null when the task does not exist or is archived, including since it was read (checked again under the locks)
     *
     * @throws TaskStartRefusedException                  not To do, or assigned to others only
     * @throws BlockedTaskStatusChangeException           the task is blocked
     * @throws InvalidStatusTransitionException
     * @throws ReopeningOutsideActiveSprintException
     * @throws InactiveDeveloperException
     */
    public function start(int $id, Developer $developer): ?TaskView
    {
        $task = $this->tasks->find($id);
        if (null === $task || $task->isArchived()) {
            return null;
        }

        // The checks run under the transition locks, on the reloaded task: archived (or deleted)
        // since the read above means "not found", as for a task archived before the call.
        try {
            $this->transition->transition($task, TaskStatus::InProgress, $developer, static function (Task $locked) use ($developer): void {
                if ($locked->isArchived()) {
                    throw TaskNotFoundException::forId($locked->getId());
                }
                self::checkStartable($locked, $developer);
            });
        } catch (TaskNotFoundException) {
            return null;
        }

        return $this->views->create($task);
    }

    private static function checkStartable(Task $locked, Developer $developer): void
    {
        if (TaskStatus::ToDo !== $locked->getStatus()) {
            throw TaskStartRefusedException::notToDo($locked->getTitle(), $locked->getStatus());
        }
        $assignees = $locked->getAssignees();
        if ([] !== $assignees && !\in_array($developer, $assignees, true)) {
            throw TaskStartRefusedException::assignedToOthers($locked->getTitle());
        }
    }
}
