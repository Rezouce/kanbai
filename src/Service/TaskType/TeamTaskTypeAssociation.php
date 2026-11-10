<?php

namespace App\Service\TaskType;

use App\Domain\TaskType\Exception\ArchivedTeamException;
use App\Domain\TaskType\Exception\DeletedTaskTypeException;
use App\Domain\TaskType\Exception\InvalidReplacementTaskTypeException;
use App\Domain\TaskType\Exception\NotTeamMemberException;
use App\Domain\TaskType\Exception\TaskTypeNotAssociatedException;
use App\Domain\TaskType\Exception\TaskTypeStillUsedByTeamTasksException;
use App\Domain\TaskType\ReassignmentScope;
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
 * the new association, or the association sees the deleted type. Dissociating with
 * reassignment share-locks the replacement type row the same way. Pending (unflushed)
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
     * Refused when not associated (nothing changes). Archived teams included (cleanup, e.g.
     * before deleting the type). The type and the associations of other teams are kept.
     *
     * Without replacement, refused while tasks of the team use the type. With a replacement
     * (an active type associated with the team, other than $taskType) and a scope, the tasks
     * of the team using the type (archived ones included; Done ones only for
     * ReassignmentScope::All) are moved to it first. Statuses, approvals (re-evaluated on the
     * fly by ReadyForWork against the replacement's rules) and sprint history
     * (SprintOccurrence::typeAtEntry) are kept. All-or-nothing: one transaction; a failing
     * flush rolls everything back (and, as any failed flush, closes the EntityManager).
     *
     * @throws NotTeamMemberException                when the actor is not a member of the team
     * @throws TaskTypeNotAssociatedException        when the type is not associated with the team
     * @throws TaskTypeStillUsedByTeamTasksException when tasks of the team (archived ones included) use the type and no replacement is given
     * @throws InvalidReplacementTaskTypeException   when the replacement is the type itself, soft-deleted or not associated with the team
     * @throws \InvalidArgumentException             when only one of $replacement and $scope is given
     */
    public function dissociate(Team $team, TaskType $taskType, Developer $actor, ?TaskType $replacement = null, ?ReassignmentScope $scope = null): void
    {
        if ((null === $replacement) !== (null === $scope)) {
            throw new \InvalidArgumentException('A replacement type and a reassignment scope must be given together.');
        }

        $this->inTransaction(function () use ($team, $taskType, $actor, $replacement, $scope): void {
            $this->lockTeamOf($team, $actor);

            $association = $this->associations->findOneByTeamAndType($team, $taskType);
            if (null === $association) {
                throw TaskTypeNotAssociatedException::withTeam($taskType->getName(), $team->getName());
            }

            if (null === $replacement || null === $scope) {
                if ($this->tasks->existsByTeamAndType($team, $taskType)) {
                    throw TaskTypeStillUsedByTeamTasksException::forTeam($taskType->getName(), $team->getName());
                }
            } else {
                $this->checkReplacement($team, $taskType, $replacement);
                foreach ($this->tasks->findByTeamAndType($team, $taskType, ReassignmentScope::All === $scope) as $task) {
                    $task->reassignType($replacement);
                }
            }

            $this->entityManager->remove($association);
            $this->entityManager->flush();
        });
    }

    /**
     * Same refusals as dissociate() that come before the replacement is looked at (membership,
     * then association), without changing anything. For callers whose replacement cannot be
     * resolved: the refusal on the type takes precedence over the unknown replacement.
     *
     * @throws NotTeamMemberException         when the actor is not a member of the team
     * @throws TaskTypeNotAssociatedException when the type is not associated with the team
     */
    public function assertDissociable(Team $team, TaskType $taskType, Developer $actor): void
    {
        if (!$team->hasMember($actor)) {
            throw NotTeamMemberException::cannotChangeTaskTypes($team->getName());
        }
        if (null === $this->associations->findOneByTeamAndType($team, $taskType)) {
            throw TaskTypeNotAssociatedException::withTeam($taskType->getName(), $team->getName());
        }
    }

    /**
     * Share-locks the replacement row (FOR SHARE, reloading `deletedAt`), serializing with
     * TaskTypeDeletion, then checks it can receive the tasks. Its association with the team
     * cannot vanish meanwhile: dissociations of this team wait for the team row lock.
     */
    private function checkReplacement(Team $team, TaskType $taskType, TaskType $replacement): void
    {
        if ($replacement === $taskType || $replacement->getId() === $taskType->getId()) {
            throw InvalidReplacementTaskTypeException::sameType($taskType->getName());
        }

        $this->entityManager->refresh($replacement, LockMode::PESSIMISTIC_READ);
        if ($replacement->isDeleted()) {
            throw InvalidReplacementTaskTypeException::deleted($replacement->getName());
        }
        if (!$this->associations->isAssociated($team, $replacement)) {
            throw InvalidReplacementTaskTypeException::notAssociated($replacement->getName(), $team->getName());
        }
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
