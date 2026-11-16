<?php

namespace App\Service\TaskType;

use App\Domain\ConfirmationRequiredException;
use App\Domain\TaskType\Exception\TaskTypeInUseException;
use App\Entity\TaskType;
use App\Repository\TaskRepository;
use App\Repository\TeamTaskTypeRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes (soft delete) task types: single entry point for every type deletion.
 * Definitive: there is no restore.
 *
 * A type can only be deleted once it is dissociated from every team
 * and no task (archived ones included) references it anymore.
 */
final class TaskTypeDeletion
{
    public function __construct(
        private readonly TeamTaskTypeRepository $teamTaskTypes,
        private readonly TaskRepository $tasks,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The type row is locked (SELECT ... FOR UPDATE) while checking, so a team association
     * or a task created concurrently (their foreign key takes a share lock on that row) is
     * either seen by the checks or waits for the deletion.
     *
     * @throws TaskTypeInUseException when the type is still associated with a team or used by a task
     * @throws ConfirmationRequiredException $confirmed is false (checked after the rules above, before any write)
     */
    public function delete(TaskType $taskType, bool $confirmed = true): void
    {
        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the
        // EntityManager on any exception, refusals included.
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $this->entityManager->lock($taskType, LockMode::PESSIMISTIC_WRITE);

            if ($this->teamTaskTypes->hasAnyTeam($taskType)) {
                throw TaskTypeInUseException::associatedWithTeams($taskType->getName());
            }

            if ($this->tasks->existsByType($taskType)) {
                throw TaskTypeInUseException::usedByTasks($taskType->getName());
            }

            if (!$confirmed) {
                throw ConfirmationRequiredException::for('delete a task type');
            }

            $taskType->markAsDeleted();
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }
}
