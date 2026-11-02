<?php

namespace App\Service\TaskType;

use App\Domain\TaskType\Exception\InvalidRequiredApprovalsException;
use App\Domain\TaskType\Exception\TaskTypeNotAssociatedException;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use App\Repository\TeamTaskTypeRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Editing the rules of a type/team association (required approvals, mandatory story
 * points), API and, later, MCP. Any developer may do it (no actor, no membership check),
 * archived teams included (editing rules is not new work).
 *
 * The new rules apply immediately to existing tasks: Ready for work is computed on the fly
 * (App\Service\Task\ReadyForWork), so nothing is re-evaluated here; approvals are kept;
 * tasks already in an active sprint without story points stay there (the story points
 * rule is only checked when a task enters a sprint).
 *
 * Concurrency: runs in a transaction that locks the team row (same lock as
 * TeamTaskTypeAssociation, so a concurrent dissociation cannot interleave), then the
 * association row (SELECT ... FOR UPDATE through refresh(), reloading its current rules),
 * so two concurrent partial edits never lose each other's change.
 */
final class TeamTaskTypeRules
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TeamTaskTypeRepository $associations,
    ) {
    }

    /**
     * Partial update: a null rule is left unchanged. Nothing is changed when refused.
     *
     * @throws InvalidRequiredApprovalsException when $requiredApprovals is negative
     * @throws TaskTypeNotAssociatedException    when the type is not associated with the team
     */
    public function update(Team $team, TaskType $taskType, ?int $requiredApprovals, ?bool $storyPointsRequired): TeamTaskType
    {
        // Validated before anything is changed, so that no rule is half-applied.
        if (null !== $requiredApprovals && $requiredApprovals < 0) {
            throw InvalidRequiredApprovalsException::negative($requiredApprovals);
        }

        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the
        // EntityManager on any exception, refusals included.
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $this->entityManager->refresh($team, LockMode::PESSIMISTIC_WRITE);

            $association = $this->associations->findOneByTeamAndType($team, $taskType);
            if (null === $association) {
                throw TaskTypeNotAssociatedException::withTeam($taskType->getName(), $team->getName());
            }
            $this->entityManager->refresh($association, LockMode::PESSIMISTIC_WRITE);

            if (null !== $requiredApprovals) {
                $association->changeRequiredApprovals($requiredApprovals);
            }
            if (null !== $storyPointsRequired) {
                $association->changeStoryPointsRequired($storyPointsRequired);
            }
            $this->entityManager->flush();
            $connection->commit();

            return $association;
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }
}
