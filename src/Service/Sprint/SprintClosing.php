<?php

namespace App\Service\Sprint;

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
 * - The tasks are left as they are: current status, backlog position and blockage kept. Done tasks
 *   are out of the backlog (so of later sprints) and cannot be reopened outside an active sprint
 *   (TaskStatusTransition); the others can be selected in a later sprint.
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
     */
    public function close(int $teamId, array $entriesByTaskId, Developer $author): Sprint
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $result = $this->recording->record($teamId, $entriesByTaskId, $author);

            $sprint = $result->sprint;
            $sprint->close(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
            $this->entityManager->flush();
            $connection->commit();

            return $sprint;
        } catch (InvalidSprintTeamException|NoActiveSprintException|InvalidSprintClosingTaskException|SprintClosingRefusedException $e) {
            // Business errors are raised by the validation, before any write.
            $connection->rollBack();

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
