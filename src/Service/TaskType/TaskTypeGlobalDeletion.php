<?php

namespace App\Service\TaskType;

use App\Domain\ConfirmationRequiredException;
use App\Domain\TaskType\Exception\DeletedTaskTypeException;
use App\Domain\TaskType\Exception\InvalidReplacementTaskTypeException;
use App\Domain\TaskType\TaskTypeDeletionImpact;
use App\Domain\TaskType\TaskTypeDeletionImpactTeam;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\TaskRepository;
use App\Repository\TeamRepository;
use App\Repository\TeamTaskTypeRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Global deletion of a task type with reassignment of ALL its tasks (TASK 025), any
 * developer. The deletion without replacement (type used by no task, associations dropped implicitly) stays in TaskTypeDeletion.
 *
 * Every task of the type (every team and status, archived ones included) is moved to the
 * replacement (Task::reassignType(): statuses and approvals kept, approvals re-evaluated on
 * the fly by ReadyForWork; sprint history keeps SprintOccurrence::typeAtEntry). The
 * replacement is associated, with the default rules, with every team associated with the
 * type or having tasks of it (archived teams included: they stay archived; this bypasses
 * TeamTaskTypeAssociation::associate(), which refuses archived teams); existing associations
 * of the replacement keep their rules. The associations of the type are removed, then the
 * type is soft-deleted. All-or-nothing: one transaction.
 *
 * Lock order, the same as the per-team use cases (team row, then type rows) so that they
 * cannot deadlock with this one: the rows of the concerned teams in ascending id order
 * (FOR UPDATE), then the type row (FOR UPDATE, like TaskTypeDeletion: no association nor
 * task of the type can appear afterwards, their FK share-locking that row), then the
 * replacement row (FOR SHARE, serializing with its own deletion). Teams which became
 * concerned between the first lookup and the type lock (association or task committed
 * meanwhile) are locked after it, in ascending id order too.
 */
final class TaskTypeGlobalDeletion
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TaskRepository $tasks,
        private readonly TeamRepository $teams,
        private readonly TeamTaskTypeRepository $associations,
    ) {
    }

    public function impact(TaskType $taskType): TaskTypeDeletionImpact
    {
        $countByTeam = $this->tasks->countByTeamForType($taskType);
        /** @var array<int, Team> $teamsById */
        $teamsById = [];
        $associated = [];
        foreach ($this->associations->findTeamsForType($taskType) as $team) {
            $teamsById[(int) $team->getId()] = $team;
            $associated[(int) $team->getId()] = true;
        }
        $missing = array_values(array_diff(array_keys($countByTeam), array_keys($teamsById)));
        if ([] !== $missing) {
            foreach ($this->teams->findBy(['id' => $missing]) as $team) {
                $teamsById[(int) $team->getId()] = $team;
            }
        }

        $entries = array_map(
            static fn (Team $team): TaskTypeDeletionImpactTeam => new TaskTypeDeletionImpactTeam(
                $team,
                isset($associated[(int) $team->getId()]),
                $countByTeam[(int) $team->getId()] ?? 0,
            ),
            array_values($teamsById),
        );
        usort($entries, static fn (TaskTypeDeletionImpactTeam $a, TaskTypeDeletionImpactTeam $b): int => [$a->team->getName(), $a->team->getId()] <=> [$b->team->getName(), $b->team->getId()]);

        return new TaskTypeDeletionImpact(array_sum($countByTeam), $entries);
    }

    /**
     * Pending (unflushed) changes of the two types and of the concerned teams are discarded
     * (the type rows are refreshed under lock).
     *
     * @throws InvalidReplacementTaskTypeException when the replacement is the type itself or is soft-deleted; nothing changed
     * @throws DeletedTaskTypeException            when the type itself was deleted concurrently; nothing changed
     * @throws ConfirmationRequiredException      $confirmed is false (checked after the rules above, before any write)
     */
    public function deleteWithReassignment(TaskType $taskType, TaskType $replacement, bool $confirmed = true): void
    {
        if ($replacement === $taskType || $replacement->getId() === $taskType->getId()) {
            throw InvalidReplacementTaskTypeException::sameType($taskType->getName());
        }

        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the
        // EntityManager on any exception, refusals included.
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $teams = $this->lockTeams($this->concernedTeamIds($taskType), []);

            $this->entityManager->refresh($taskType, LockMode::PESSIMISTIC_WRITE);
            if ($taskType->isDeleted()) {
                throw DeletedTaskTypeException::alreadyDeleted($taskType->getName());
            }
            $this->entityManager->refresh($replacement, LockMode::PESSIMISTIC_READ);
            if ($replacement->isDeleted()) {
                throw InvalidReplacementTaskTypeException::deleted($replacement->getName());
            }

            $teams = $this->lockTeams($this->concernedTeamIds($taskType), $teams);

            if (!$confirmed) {
                throw ConfirmationRequiredException::for('delete a task type');
            }

            foreach ($teams as $team) {
                if (!$this->associations->isAssociated($team, $replacement)) {
                    $this->entityManager->persist(new TeamTaskType($team, $replacement));
                }
            }
            foreach ($this->tasks->findByType($taskType) as $task) {
                $task->reassignType($replacement);
            }
            foreach ($this->associations->findByTaskType($taskType) as $association) {
                $this->entityManager->remove($association);
            }
            $taskType->markAsDeleted();

            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }

    /**
     * Teams associated with the type or having tasks of it (archived ones included).
     *
     * @return list<int> ascending
     */
    private function concernedTeamIds(TaskType $taskType): array
    {
        $ids = array_values(array_unique([
            ...$this->associations->findTeamIdsForType($taskType),
            ...$this->tasks->findTeamIdsByType($taskType),
        ]));
        sort($ids);

        return $ids;
    }

    /**
     * Locks the teams not locked yet, in ascending id order.
     *
     * @param list<int>       $ids
     * @param array<int, Team> $locked already locked teams, by id
     *
     * @return array<int, Team> every locked team, by id
     */
    private function lockTeams(array $ids, array $locked): array
    {
        $missing = array_values(array_diff($ids, array_keys($locked)));
        foreach ($this->teams->lockByIds($missing) as $team) {
            $locked[(int) $team->getId()] = $team;
        }

        return $locked;
    }
}
