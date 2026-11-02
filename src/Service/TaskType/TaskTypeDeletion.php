<?php

namespace App\Service\TaskType;

use App\Domain\TaskType\Exception\TaskTypeInUseException;
use App\Entity\TaskType;
use App\Repository\TaskRepository;
use App\Repository\TeamTaskTypeRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes (soft delete) task types: single entry point for every type deletion.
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
     * @throws TaskTypeInUseException when the type is still associated with a team or used by a task
     */
    public function delete(TaskType $taskType): void
    {
        if ($this->teamTaskTypes->hasAnyTeam($taskType)) {
            throw TaskTypeInUseException::associatedWithTeams($taskType->getName());
        }

        if ($this->tasks->existsByType($taskType)) {
            throw TaskTypeInUseException::usedByTasks($taskType->getName());
        }

        $taskType->markAsDeleted();
        $this->entityManager->flush();
    }
}
