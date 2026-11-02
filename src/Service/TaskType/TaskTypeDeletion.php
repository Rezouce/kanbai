<?php

namespace App\Service\TaskType;

use App\Domain\TaskType\Exception\TaskTypeInUseException;
use App\Entity\TaskType;
use App\Repository\TeamTaskTypeRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes (soft delete) task types: single entry point for every type deletion.
 *
 * A type can only be deleted once it is dissociated from every team.
 * TODO TASK 006: also refuse while tasks still reference the type (they must be reassigned first).
 */
final class TaskTypeDeletion
{
    public function __construct(
        private readonly TeamTaskTypeRepository $teamTaskTypes,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws TaskTypeInUseException when the type is still associated with a team
     */
    public function delete(TaskType $taskType): void
    {
        if ($this->teamTaskTypes->hasAnyTeam($taskType)) {
            throw TaskTypeInUseException::associatedWithTeams($taskType->getName());
        }

        $taskType->markAsDeleted();
        $this->entityManager->flush();
    }
}
