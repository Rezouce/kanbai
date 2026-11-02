<?php

namespace App\Service\TaskType;

use App\Domain\TaskType\Exception\ArchivedTeamException;
use App\Domain\TaskType\Exception\DeletedTaskTypeException;
use App\Domain\TaskType\Exception\NotTeamMemberException;
use App\Domain\TaskType\Exception\TaskTypeStillUsedByTeamTasksException;
use App\Entity\Developer;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\TaskRepository;
use App\Repository\TeamTaskTypeRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Type/team association use cases (API and, later, MCP). Only members of the team may
 * associate or dissociate its types. Each association has its own rules (defaults:
 * 2 approvals, story points required).
 *
 * Concurrency: each change runs in a transaction that locks the team row
 * (SELECT ... FOR UPDATE through EntityManager::refresh(), which also reloads the members),
 * so the membership and archived checks cannot race with a membership removal or an
 * archiving, and concurrent associations of one pair are serialized (the second one finds
 * the row of the first instead of violating the unique constraint). Associating also
 * share-locks the type row (SELECT ... FOR SHARE, reloading `deletedAt`), which
 * serializes it with TaskTypeDeletion (FOR UPDATE on that row): either the deletion sees
 * the new association, or the association sees the deleted type. Pending (unflushed)
 * changes of the team and type entities are discarded by the refreshes.
 */
final class TeamTaskTypeAssociation
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TeamTaskTypeRepository $associations,
        private readonly TaskRepository $tasks,
    ) {
    }

    /**
     * @return list<TeamTaskType> associations of the team (soft-deleted types excluded), ordered by type name
     */
    public function list(Team $team): array
    {
        return $this->associations->findForTeam($team);
    }

    /**
     * Idempotent: an existing association is returned with its rules unchanged.
     *
     * @throws NotTeamMemberException   when the actor is not a member of the team
     * @throws ArchivedTeamException    when the team is archived
     * @throws DeletedTaskTypeException when the type is soft-deleted
     */
    public function associate(Team $team, TaskType $taskType, Developer $actor): TeamTaskType
    {
        return $this->associateReportingCreation($team, $taskType, $actor)[0];
    }

    /**
     * Same as associate(), also telling whether the association was created by this call
     * (false when it already existed), e.g. for a 201/200 response.
     *
     * @return array{TeamTaskType, bool}
     *
     * @throws NotTeamMemberException   when the actor is not a member of the team
     * @throws ArchivedTeamException    when the team is archived
     * @throws DeletedTaskTypeException when the type is soft-deleted
     */
    public function associateReportingCreation(Team $team, TaskType $taskType, Developer $actor): array
    {
        return $this->inTransaction(function () use ($team, $taskType, $actor): array {
            $this->lockTeamOf($team, $actor);
            if ($team->isArchived()) {
                throw ArchivedTeamException::cannotAssociate($team->getName());
            }

            $this->entityManager->refresh($taskType, LockMode::PESSIMISTIC_READ);
            if ($taskType->isDeleted()) {
                throw DeletedTaskTypeException::cannotAssociate($taskType->getName());
            }

            $association = $this->associations->findOneByTeamAndType($team, $taskType);
            if (null !== $association) {
                return [$association, false];
            }

            $association = new TeamTaskType($team, $taskType);
            $this->entityManager->persist($association);
            $this->entityManager->flush();

            return [$association, true];
        });
    }

    /**
     * No-op when not associated. Archived teams included (cleanup, e.g. before deleting
     * the type). The type and the associations of other teams are kept.
     *
     * @throws NotTeamMemberException                when the actor is not a member of the team
     * @throws TaskTypeStillUsedByTeamTasksException when tasks of the team (archived ones included) use the type
     */
    public function dissociate(Team $team, TaskType $taskType, Developer $actor): void
    {
        $this->inTransaction(function () use ($team, $taskType, $actor): void {
            $this->lockTeamOf($team, $actor);

            $association = $this->associations->findOneByTeamAndType($team, $taskType);
            if (null === $association) {
                return;
            }

            // TASK 024 will reassign those tasks to another type of the team instead.
            if ($this->tasks->existsByTeamAndType($team, $taskType)) {
                throw TaskTypeStillUsedByTeamTasksException::forTeam($taskType->getName(), $team->getName());
            }

            $this->entityManager->remove($association);
            $this->entityManager->flush();
        });
    }

    /** Locks the team row, reloading its members, and checks that the actor is one of them. */
    private function lockTeamOf(Team $team, Developer $actor): void
    {
        $this->entityManager->refresh($team, LockMode::PESSIMISTIC_WRITE);
        if (!$team->hasMember($actor)) {
            throw NotTeamMemberException::cannotChangeTaskTypes($team->getName());
        }
    }

    /**
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return T
     */
    private function inTransaction(\Closure $operation): mixed
    {
        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the
        // EntityManager on any exception, refusals included.
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $result = $operation();
            $connection->commit();

            return $result;
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }
}
