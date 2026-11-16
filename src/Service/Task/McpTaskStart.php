<?php

namespace App\Service\Task;

use App\Domain\Developer\Exception\InactiveDeveloperException;
use App\Domain\Task\Exception\BlockedTaskStatusChangeException;
use App\Domain\Task\Exception\InvalidStatusTransitionException;
use App\Domain\Task\Exception\InvalidTaskTeamException;
use App\Domain\Task\Exception\ReopeningOutsideActiveSprintException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Domain\Task\Exception\TaskStartRefusedException;
use App\Domain\Task\TaskStatus;
use App\Dto\TaskView;
use App\Entity\Developer;
use App\Entity\Task;
use App\Repository\TaskRepository;
use App\Repository\TeamRepository;

/**
 * To do -> In progress for the MCP, on behalf of the developer of the token. TaskStatusTransition
 * owns the transition rules (blocking, allowed pairs, auto-assignment of an unassigned task). The
 * MCP adds three rules: only a To do task is started, a task assigned to developers among whom
 * the developer is not is refused (the assignees are never modified when the developer is among
 * them), and so is a task of a team the developer is not a member of (TASK 179, same refusal as
 * create_task for a team that is not one of the developer's: InvalidTaskTeamException::notMember).
 * Membership is read from the database under the team row lock taken by the transition, never
 * from the members collection of the loaded team, which may be stale.
 *
 * canStart() is the single statement of these rules for the read side (get_task availableTools).
 */
final readonly class McpTaskStart
{
    public function __construct(
        private TaskRepository $tasks,
        private TaskStatusTransition $transition,
        private TeamRepository $teams,
        private TaskViewFactory $views,
    ) {
    }

    /**
     * Whether start_task would succeed for the developer, from facts the caller has read:
     * To do, not blocked, in an active sprint, unassigned or assigned to the developer, and the
     * developer is a member of the team.
     */
    public static function canStart(Task $task, Developer $developer, bool $inActiveSprint, bool $isTeamMember): bool
    {
        $assignees = $task->getAssignees();

        return TaskStatus::ToDo === $task->getStatus()
            && !$task->isBlocked()
            && $inActiveSprint
            && ([] === $assignees || \in_array($developer, $assignees, true))
            && $isTeamMember;
    }

    /**
     * @return TaskView|null null when the task does not exist or is archived, including since it was read (checked again under the locks)
     *
     * @throws TaskStartRefusedException                  not To do, or assigned to others only
     * @throws InvalidTaskTeamException                   the developer is not a member of the team of the task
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
            $this->transition->transition($task, TaskStatus::InProgress, $developer, function (Task $locked) use ($developer): void {
                if ($locked->isArchived()) {
                    throw TaskNotFoundException::forId($locked->getId());
                }
                self::checkStartable($locked, $developer);
                // Read from the database under the team row lock: the loaded members may be stale.
                if (!$this->teams->isMember($locked->getTeam(), $developer)) {
                    throw InvalidTaskTeamException::notMember($locked->getTeam()->getId());
                }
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
