<?php

namespace App\Service\Sprint;

use App\Domain\Sprint\Exception\InvalidSprintStartTaskException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\NoActiveSprintException;
use App\Domain\Sprint\Exception\SprintTaskAdditionRefusedException;
use App\Domain\Sprint\SprintTaskAdditionRule;
use App\Domain\Task\TaskStatus;
use App\Entity\SprintOccurrence;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\SprintRepository;
use App\Repository\TaskRepository;
use App\Repository\TeamRepository;
use App\Repository\TeamTaskTypeRepository;
use App\Service\Task\ReadyForWork;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Adding a task to the active sprint of a team (TASK 051), reused by the API and the MCP.
 *
 * - One transaction locking, in this order, the team row (TeamRepository::lockByIds()), the task
 *   row (FOR UPDATE), then the (team, type) rules (FOR SHARE); everything is read again then.
 * - The task must be in the backlog of the team and follow App\Domain\Sprint\SprintTaskAdditionRule
 *   (not in the sprint yet, not blocked, Ready for work, story points when required).
 * - It becomes a Not planned occurrence (SprintOccurrence::addedDuringSprint()). A task that never
 *   took part in a sprint enters in To do, the others keep their status. The backlog position is
 *   left untouched.
 * - On a business error nothing is written and the entity manager stays open; on a failure after
 *   something was persisted it is closed.
 */
final readonly class SprintTaskAddition
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TeamRepository $teams,
        private TaskRepository $tasks,
        private TeamTaskTypeRepository $teamTaskTypes,
        private SprintRepository $sprints,
        private SprintOccurrenceRepository $occurrences,
        private ReadyForWork $readyForWork,
    ) {
    }

    /**
     * @throws InvalidSprintTeamException         unknown or archived team
     * @throws NoActiveSprintException            the team has no active sprint
     * @throws InvalidSprintStartTaskException    the task is not in the backlog of the team
     * @throws SprintTaskAdditionRefusedException the rule refuses the task
     */
    public function add(int $teamId, int $taskId): SprintOccurrence
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        $written = false;

        try {
            $this->teams->lockByIds([$teamId]);
            $team = $this->teams->find($teamId);
            if (null === $team) {
                throw InvalidSprintTeamException::notFound($teamId);
            }
            if ($team->isArchived()) {
                throw InvalidSprintTeamException::archived($team->getName());
            }
            $sprint = $this->sprints->findActiveForTeam($team);
            if (null === $sprint) {
                throw NoActiveSprintException::forTeam($team->getName());
            }

            $task = $this->tasks->lockByIds([$taskId])[0] ?? null;
            if (null === $task || $task->getTeam()->getId() !== $team->getId() || $task->isArchived() || TaskStatus::Done === $task->getStatus()) {
                throw InvalidSprintStartTaskException::notInBacklog($taskId);
            }

            $required = true;
            foreach ($this->teamTaskTypes->lockForTeam($team) as $association) {
                if ($association->getTaskType()->getId() === $task->getType()->getId()) {
                    $required = $association->areStoryPointsRequired();
                }
            }

            $violation = SprintTaskAdditionRule::check(
                $this->occurrences->isInActiveSprint($task),
                $task->isBlocked(),
                $this->readyForWork->evaluateMany([$task])[$taskId] ?? false,
                $task->getStoryPoints(),
                $required,
            );
            if (null !== $violation) {
                throw SprintTaskAdditionRefusedException::create($taskId, $violation);
            }

            $written = true;
            if (!$this->occurrences->hasParticipatedInASprint($task)) {
                $task->moveToStatus(TaskStatus::ToDo);
            }
            $occurrence = SprintOccurrence::addedDuringSprint($sprint, $task);
            $this->entityManager->persist($occurrence);
            $this->entityManager->flush();
            $connection->commit();

            return $occurrence;
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            if ($written) {
                $this->entityManager->close();
            }

            throw $e;
        }
    }
}
