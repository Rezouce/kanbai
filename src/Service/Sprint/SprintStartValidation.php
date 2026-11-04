<?php

namespace App\Service\Sprint;

use App\Domain\Sprint\Exception\EmptySprintSelectionException;
use App\Domain\Sprint\Exception\InvalidSprintStartTaskException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\TeamHasActiveSprintException;
use App\Domain\Sprint\PlannedStoryPoints;
use App\Domain\Sprint\SprintStartRule;
use App\Domain\Task\TaskStatus;
use App\Entity\Task;
use App\Repository\TaskRepository;
use App\Repository\TeamRepository;
use App\Repository\TeamTaskTypeRepository;
use App\Service\Task\ReadyForWork;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Validations at the real start of a sprint (TASK 049), reused by the start itself (TASK 050)
 * inside its transaction: the selected tasks must be in the backlog of the team, Ready for work,
 * and follow App\Domain\Sprint\SprintStartRule (story points required by the type/team rules)
 * and App\Domain\Sprint\PlannedStoryPoints; tasks without story points allowed by the rules
 * need a confirmation (SprintStartValidationResult::canStart()).
 *
 * Concurrency: runs inside the caller's transaction and locks, in this order, the team row
 * (TeamRepository::lockByIds()), the task rows (FOR UPDATE), then the (team, type) rules and
 * their types (FOR SHARE); everything is read again at that moment. Nothing is written.
 */
final readonly class SprintStartValidation
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TeamRepository $teams,
        private TaskRepository $tasks,
        private TeamTaskTypeRepository $teamTaskTypes,
        private SprintTeamSelection $teamSelection,
        private ReadyForWork $readyForWork,
    ) {
    }

    /**
     * @param array<int, float|null> $plannedByTaskId the selected tasks (task id => planned
     *                                                story points, null = empty)
     *
     * @throws \LogicException                 outside a transaction
     * @throws InvalidSprintTeamException      unknown or archived team
     * @throws TeamHasActiveSprintException    the team already has an active sprint
     * @throws EmptySprintSelectionException   no task
     * @throws InvalidSprintStartTaskException a task not in the backlog of the team
     */
    public function validate(int $teamId, array $plannedByTaskId, bool $confirmMissingStoryPoints): SprintStartValidationResult
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('The sprint start validation must run inside a transaction.');
        }

        $this->teams->lockByIds([$teamId]);
        $team = $this->teamSelection->select($teamId);

        if ([] === $plannedByTaskId) {
            throw EmptySprintSelectionException::noTask();
        }

        $taskIds = array_map(intval(...), array_keys($plannedByTaskId));
        $tasks = [];
        foreach ($this->tasks->lockByIds($taskIds) as $task) {
            $tasks[(int) $task->getId()] = $task;
        }
        foreach ($taskIds as $taskId) {
            $task = $tasks[$taskId] ?? null;
            if (null === $task || $task->getTeam()->getId() !== $team->getId() || $task->isArchived() || TaskStatus::Done === $task->getStatus()) {
                throw InvalidSprintStartTaskException::notInBacklog($taskId);
            }
        }

        $requiredByTypeId = [];
        foreach ($this->teamTaskTypes->lockForTeam($team) as $association) {
            $requiredByTypeId[$association->getTaskType()->getId()] = $association->areStoryPointsRequired();
        }

        // Backlog order.
        $tasks = array_values($tasks);
        usort($tasks, static fn (Task $a, Task $b): int => [$a->getBacklogPosition(), $a->getId()] <=> [$b->getBacklogPosition(), $b->getId()]);
        $ready = $this->readyForWork->evaluateMany($tasks);

        $items = [];
        foreach ($tasks as $task) {
            $estimated = $task->getStoryPoints();
            $planned = $plannedByTaskId[(int) $task->getId()];
            $required = $requiredByTypeId[$task->getType()->getId()] ?? true;
            $readyForWork = $ready[$task->getId()] ?? false;

            $items[] = new SprintStartValidationItem(
                $task,
                $estimated,
                $planned,
                $required,
                $readyForWork,
                SprintStartRule::isMissingStoryPoints($estimated, $planned),
                SprintStartRule::check($readyForWork, $estimated, $planned, $required),
                PlannedStoryPoints::check($planned, $estimated, $required),
            );
        }

        return new SprintStartValidationResult($team, $items, $confirmMissingStoryPoints);
    }
}
