<?php

namespace App\Service\Sprint;

use App\Domain\Sprint\Exception\EmptySprintSelectionException;
use App\Domain\Sprint\Exception\InvalidSprintSelectionBoundException;
use App\Domain\Sprint\Exception\InvalidSprintStartTaskException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\SprintSelectionChangedException;
use App\Domain\Sprint\Exception\SprintStartRefusedException;
use App\Domain\Sprint\Exception\TeamHasActiveSprintException;
use App\Domain\Sprint\PlannedStoryPoints;
use App\Domain\Sprint\SprintSelectionBound;
use App\Domain\Task\TaskStatus;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Team;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\SprintRepository;
use App\Service\Task\Backlog;
use App\Service\Task\BacklogOptions;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Manual start of a sprint (TASK 050), reused by the API and the MCP.
 *
 * - One transaction: SprintStartValidation runs first (team row locked, then tasks, then type
 *   rules; state read at that moment) and must allow the start.
 * - The sprint gets the team's next number (closed sprints included, from 1, per team), the
 *   generated name "Sprint <number> - <team name>" (never changed) and starts now.
 * - A selected task in violation "missing_required_story_points" is excluded (TASK 163): no occurrence,
 *   untouched, not counted in the planned total. A task not Ready for work refuses the start, and so
 *   does a selection left empty by the exclusion.
 * - The submitted tasks must still be the selection of App\Domain\Sprint\SprintSelectionBound on the
 *   current team backlog, the bound being the last submitted task (TASK 164): a strict prefix of the
 *   backlog, none skipped, Ready for work or not. Checked under the locks, after the Ready for work and
 *   story points refusals; otherwise SprintSelectionChangedException and nothing is written.
 * - Each kept task becomes a planned occurrence (SprintOccurrence::planned()): a task that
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
        private Backlog $backlog,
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
        return $this->startWithExclusions($teamId, $plannedByTaskId, $confirmMissingStoryPoints, $confirmCapacityWarning)->sprint;
    }

    /**
     * Same as start(), also reporting the tasks excluded (TASK 163).
     *
     * @param array<int, float|null> $plannedByTaskId
     *
     * @throws InvalidSprintTeamException      unknown or archived team
     * @throws TeamHasActiveSprintException    the team already has an active sprint
     * @throws EmptySprintSelectionException   no task
     * @throws InvalidSprintStartTaskException a task not in the backlog of the team
     * @throws SprintStartRefusedException     the validation does not allow the start
     */
    public function startWithExclusions(int $teamId, array $plannedByTaskId, bool $confirmMissingStoryPoints, bool $confirmCapacityWarning = false): SprintStartOutcome
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        $written = false;

        try {
            $result = $this->validation->validate($teamId, $plannedByTaskId, $confirmMissingStoryPoints);
            if (!$result->canStart()) {
                throw SprintStartRefusedException::create($result->refusedTaskIds(), $result->hasInvalidPlannedValue(), $result->missingStoryPointsWarning() && !$result->confirmed, [] === $result->keptItems());
            }

            $team = $result->team;
            $this->assertSelectionIsBacklogPrefix($team, $result);
            $kept = $result->keptItems();
            $total = PlannedStoryPoints::total(array_map(static fn (SprintStartValidationItem $item): ?float => $item->plannedStoryPoints, $kept));
            if (!$this->capacity->check($team, $total, $confirmCapacityWarning)->allowsContinuing()) {
                throw SprintStartRefusedException::capacityWarningNotConfirmed();
            }

            $number = $this->sprints->findMaxNumberForTeam($team) + 1;
            $sprint = new Sprint($team, $number, \sprintf('Sprint %d - %s', $number, $team->getName()));

            $written = true;
            $this->entityManager->persist($sprint);
            foreach ($kept as $item) {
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

            return new SprintStartOutcome($sprint, $result->excludedTaskIds());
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

    /**
     * @throws SprintSelectionChangedException
     */
    private function assertSelectionIsBacklogPrefix(Team $team, SprintStartValidationResult $result): void
    {
        $submitted = array_map(static fn (SprintStartValidationItem $item): int => (int) $item->task->getId(), $result->items);
        if ([] === $submitted) {
            return;
        }

        $readyByTaskId = [];
        foreach ($this->backlog->forTeam($team, new BacklogOptions()) as $entry) {
            $readyByTaskId[(int) $entry->task->getId()] = $entry->readyForWork;
        }

        try {
            $expected = SprintSelectionBound::select($readyByTaskId, $submitted[\count($submitted) - 1]);
        } catch (InvalidSprintSelectionBoundException) {
            throw SprintSelectionChangedException::create();
        }

        if ($expected !== $submitted) {
            throw SprintSelectionChangedException::create();
        }
    }
}
