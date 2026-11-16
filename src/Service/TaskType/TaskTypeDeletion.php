<?php

namespace App\Service\TaskType;

use App\Domain\ConfirmationRequiredException;
use App\Domain\TaskType\Exception\TaskTypeInUseException;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Repository\TaskRepository;
use App\Repository\TeamRepository;
use App\Repository\TeamTaskTypeRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes (soft delete) task types: single entry point for every type deletion.
 * Definitive: there is no restore.
 *
 * A type can only be deleted once no task (archived ones included) references it anymore.
 * Its associations with teams (archived ones included) do not prevent it: they are removed
 * implicitly, in the same transaction (TASK 169, lifting the TASK 021 rule).
 */
final class TaskTypeDeletion
{
    public function __construct(
        private readonly TeamTaskTypeRepository $teamTaskTypes,
        private readonly TaskRepository $tasks,
        private readonly TeamRepository $teams,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The type row is locked (SELECT ... FOR UPDATE) while checking, so a team association
     * or a task created concurrently (their foreign key takes a share lock on that row) is
     * either seen by the checks or waits for the deletion. Lock order, the same as
     * TaskTypeGlobalDeletion and the per-team use cases: the associated teams in ascending
     * id order, then the type row.
     *
     * @throws TaskTypeInUseException        when the type is still used by a task
     * @throws ConfirmationRequiredException $confirmed is false (checked after the rules above, before any write)
     */
    public function delete(TaskType $taskType, bool $confirmed = true): void
    {
        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the
        // EntityManager on any exception, refusals included.
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $locked = $this->lockTeams($this->associatedTeamIds($taskType), []);
            $this->entityManager->lock($taskType, LockMode::PESSIMISTIC_WRITE);
            // Teams associated between the first lookup and the type lock: locked after it.
            $this->lockTeams($this->associatedTeamIds($taskType), $locked);

            if ($this->tasks->existsByType($taskType)) {
                throw TaskTypeInUseException::usedByTasks($taskType->getName());
            }

            if (!$confirmed) {
                throw ConfirmationRequiredException::for('delete a task type');
            }

            foreach ($this->teamTaskTypes->findByTaskType($taskType) as $association) {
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
     * @return list<int> ascending
     */
    private function associatedTeamIds(TaskType $taskType): array
    {
        $ids = array_values(array_unique($this->teamTaskTypes->findTeamIdsForType($taskType)));
        sort($ids);

        return $ids;
    }

    /**
     * @param list<int>        $ids
     * @param array<int, Team> $locked already locked teams, by id
     *
     * @return array<int, Team>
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
