<?php

namespace App\Service\Sprint;

use App\Domain\ConfirmationRequiredException;
use App\Domain\Sprint\Exception\InvalidSprintClosingTaskException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\NoActiveSprintException;
use App\Domain\Sprint\Exception\SprintClosingRefusedException;
use App\Entity\Developer;
use App\Entity\Sprint;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Definitive closing of the active sprint of a team (TASK 054), reused by the API and the MCP.
 *
 * - One transaction (atomic): SprintClosingRecording::record() validates again (team row locked
 *   first, then the tasks) and writes the closing values and comments, then the sprint ends at the
 *   exact instant of the closing (UTC, microseconds). A closed sprint is never reopened.
 * - The tasks are left as they are (except the story points carry-over below): current status,
 *   backlog position and blockage kept. Done tasks
 *   are out of the backlog (so of later sprints) and cannot be reopened outside an active sprint
 *   (TaskStatusTransition); the others can be selected in a later sprint.
 * - Exception (TASK 159): the estimated story points of a task that is not Done take the revised
 *   remaining value, without resetting its approvals. A Done task keeps its estimate.
 * - On a business error nothing is written and the entity manager stays open; on a failure after
 *   something was written (database error) it is closed, like wrapInTransaction() does.
 */
final readonly class SprintClosing
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SprintClosingRecording $recording,
    ) {
    }

    /**
     * @param array<int, array{done: ?float, remaining: ?float, comment?: ?string}> $entriesByTaskId see SprintClosingPreparation::validate()
     *
     * @throws InvalidSprintTeamException        unknown team
     * @throws NoActiveSprintException           the team has no active sprint
     * @throws InvalidSprintClosingTaskException an entry for a task not in the active sprint
     * @throws SprintClosingRefusedException     at least one entry is refused
     * @throws ConfirmationRequiredException     $confirmed is false (checked after the validation, nothing is kept)
     */
    public function close(int $teamId, array $entriesByTaskId, Developer $author, bool $confirmed = true): Sprint
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $result = $this->recording->record($teamId, $entriesByTaskId, $author);

            if (!$confirmed) {
                throw ConfirmationRequiredException::for('close the sprint');
            }

            $sprint = $result->sprint;
            $sprint->close(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
            $this->entityManager->flush();
            $connection->commit();

            return $sprint;
        } catch (InvalidSprintTeamException|NoActiveSprintException|InvalidSprintClosingTaskException|SprintClosingRefusedException|ConfirmationRequiredException $e) {
            // Business errors are raised by the validation, before any write, except the missing
            // confirmation, raised after record()'s flush: drop the entities the rollback made stale.
            $connection->rollBack();
            if ($e instanceof ConfirmationRequiredException) {
                $this->entityManager->clear();
            }

            throw $e;
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->entityManager->close();

            throw $e;
        }
    }
}
