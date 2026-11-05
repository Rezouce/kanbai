<?php

namespace App\Service\Sprint;

use App\Domain\Sprint\Exception\EmptySprintSelectionException;
use App\Domain\Sprint\Exception\InvalidSprintStartTaskException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\SprintStartRefusedException;
use App\Domain\Sprint\Exception\TeamHasActiveSprintException;
use App\Domain\Sprint\PlannedStoryPoints;
use App\Domain\Task\TaskStatus;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\SprintRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Manual start of a sprint (TASK 050), reused by the API and the MCP.
 *
 * - One transaction: SprintStartValidation runs first (team row locked, then tasks, then type
 *   rules; state read at that moment) and must allow the start.
 * - The sprint gets the team's next number (closed sprints included, from 1, per team), the
 *   generated name "Sprint <number> - <team name>" (never changed) and starts now.
 * - Each selected task becomes a planned occurrence (SprintOccurrence::planned()): a task that
 *   never took part in a sprint enters in To do, the others keep their current status; the
 *   snapshot (status, story points, type, expected status) is taken once the status is set.
 * - A concurrent start that only the database detects (violation of the partial unique index
 *   uniq_sprint_team_active at flush) is reported as TeamHasActiveSprintException.
 * - On a business error nothing is written and the entity manager stays open; on a failure after
 *   something was persisted (database error) it is closed, like wrapInTransaction() does.
 */
final readonly class SprintStart
{
    /** Partial unique index (migration Version20261102123437): one active sprint per team. */
    private const string ACTIVE_SPRINT_INDEX = 'uniq_sprint_team_active';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SprintStartValidation $validation,
        private SprintRepository $sprints,
        private SprintOccurrenceRepository $occurrences,
        private SprintCapacityCheck $capacity,
    ) {
    }

    /**
     * @param array<int, float|null> $plannedByTaskId the selected tasks (task id => planned
     *                                                story points, null = empty)
     *
     * @throws InvalidSprintTeamException      unknown or archived team
     * @throws TeamHasActiveSprintException    the team already has an active sprint
     * @throws EmptySprintSelectionException   no task
     * @throws InvalidSprintStartTaskException a task not in the backlog of the team
     * @throws SprintStartRefusedException     the validation does not allow the start
     */
    public function start(int $teamId, array $plannedByTaskId, bool $confirmMissingStoryPoints, bool $confirmCapacityWarning = false): Sprint
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        $written = false;

        try {
            $result = $this->validation->validate($teamId, $plannedByTaskId, $confirmMissingStoryPoints);
            if (!$result->canStart()) {
                $invalidPlanned = false;
                foreach ($result->items as $item) {
                    $invalidPlanned = $invalidPlanned || null !== $item->plannedViolation;
                }

                throw SprintStartRefusedException::create($result->excludedTaskIds(), $invalidPlanned, $result->missingStoryPointsWarning() && !$result->confirmed);
            }

            $team = $result->team;
            $total = PlannedStoryPoints::total(array_map(static fn (SprintStartValidationItem $item): ?float => $item->plannedStoryPoints, $result->items));
            if (!$this->capacity->check($team, $total, $confirmCapacityWarning)->allowsContinuing()) {
                throw SprintStartRefusedException::capacityWarningNotConfirmed();
            }

            $number = $this->sprints->findMaxNumberForTeam($team) + 1;
            $sprint = new Sprint($team, $number, \sprintf('Sprint %d - %s', $number, $team->getName()));

            $written = true;
            $this->entityManager->persist($sprint);
            foreach ($result->items as $item) {
                if (!$this->occurrences->hasParticipatedInASprint($item->task)) {
                    $item->task->moveToStatus(TaskStatus::ToDo);
                }
                $this->entityManager->persist(SprintOccurrence::planned($sprint, $item->task, $item->plannedStoryPoints));
            }

            try {
                $this->entityManager->flush();
            } catch (UniqueConstraintViolationException $e) {
                // A concurrent start only the partial unique index detects (one active sprint per team).
                if (str_contains($e->getMessage(), self::ACTIVE_SPRINT_INDEX)) {
                    throw TeamHasActiveSprintException::forTeam($team->getName());
                }

                throw $e;
            }
            $connection->commit();

            return $sprint;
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
