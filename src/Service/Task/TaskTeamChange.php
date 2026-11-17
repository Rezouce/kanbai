<?php

namespace App\Service\Task;

use App\Domain\Task\Exception\ArchivedTaskException;
use App\Domain\Task\Exception\ConcurrentTaskTeamChangeException;
use App\Domain\Task\Exception\InvalidTaskTeamException;
use App\Domain\Task\Exception\InvalidTaskTypeException;
use App\Domain\Task\ClosedTaskLockRule;
use App\Domain\Task\Exception\TaskLockedAfterClosingException;
use App\Domain\Task\Exception\TaskLockedInActiveSprintException;
use App\Domain\Task\Exception\TaskNotFoundException;
use App\Entity\Developer;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\TaskRepository;
use App\Repository\TeamRepository;
use App\Repository\TeamTaskTypeRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Team change use case (TASK 032, API and, later, MCP): moves a backlog task to another team.
 *
 * - The task must not take part in an active sprint (TaskLockedInActiveSprintException); once
 *   its sprints are all closed it is in the backlog and may move.
 * - An archived task cannot change team (ArchivedTaskException), a deleted one is not found
 *   (TaskNotFoundException), both checked on the row locked.
 * - The new team must be active and differ from the current one (InvalidTaskTeamException).
 * - Type: null keeps the current type when it is associated with the new team, otherwise a
 *   type is required; a given type must be non-deleted and associated with the new team (it
 *   may differ from the current one) (InvalidTaskTypeException).
 * - The task goes on top of the new team's backlog ((minimum position of its non-archived
 *   tasks) - 1, or 0); no other position changes.
 * - Approvals are kept (no ApprovalReset): readiness follows the new (team, type) association
 *   on the fly (ReadyForWork). Project, assignees, status, story points, creator and past
 *   sprint occurrences (their sprint, typeAtEntry, snapshot) are untouched.
 * - Any developer may do it (membership not required); $actor is the author (history, later).
 *
 * Concurrency (documented lock order: team rows by ascending id, then the task row, then type
 * rows): one explicit transaction locks the old and new team rows (TeamRepository::lockByIds()),
 * reloads the new team (`archived`), then locks and reloads the task row (refresh FOR UPDATE:
 * unflushed changes of the task are discarded); if a concurrent team change moved the task in
 * between, the transaction is rolled back and retried with its new team. So the active sprint
 * check, the association check and the position computation are serialized with the use cases
 * taking the team lock of either team (creation, editing, dissociation, archiving, sprint use
 * cases). A given type row is then share-locked (FOR SHARE, reloading `deletedAt`). Every
 * refusal rolls back and is raised before the task is modified: nothing changes, neither in
 * the database nor on the Task object.
 */
final class TaskTeamChange
{
    private const int MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TeamRepository $teams,
        private readonly TaskRepository $tasks,
        private readonly TeamTaskTypeRepository $associations,
        private readonly SprintOccurrenceRepository $occurrences,
    ) {
    }

    /**
     * Moves the task and flushes.
     *
     * @throws TaskNotFoundException             the task was deleted since the caller read it
     * @throws ArchivedTaskException             the task is archived (checked under the lock)
     * @throws InvalidTaskTeamException          new team archived, or the current team
     * @throws InvalidTaskTypeException          type missing while the current one is not associated with the new team, or given type deleted / not associated with it
     * @throws TaskLockedInActiveSprintException the task is in an active sprint
     * @throws TaskLockedAfterClosingException   the task is Done in a closed sprint (TASK 117)
     * @throws ConcurrentTaskTeamChangeException the task kept changing team concurrently (after the retries)
     */
    public function move(Task $task, Team $newTeam, ?TaskType $newType, Developer $actor): void
    {
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; ++$attempt) {
            if ($this->attempt($task, $newTeam, $newType)) {
                return;
            }
        }

        throw ConcurrentTaskTeamChangeException::forTask($task->getTitle());
    }

    /**
     * @return bool false when the task changed team concurrently (rolled back, to be retried)
     */
    private function attempt(Task $task, Team $newTeam, ?TaskType $newType): bool
    {
        $currentTeam = $task->getTeam();
        if ($currentTeam->getId() === $newTeam->getId()) {
            throw InvalidTaskTeamException::sameTeam($currentTeam->getName());
        }

        $connection = $this->entityManager->getConnection();
        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the
        // EntityManager on any exception, refusals included.
        $connection->beginTransaction();

        try {
            $this->teams->lockByIds([(int) $currentTeam->getId(), (int) $newTeam->getId()]);
            $this->entityManager->refresh($newTeam);
            $this->tasks->lockById($task->getId());

            if ($task->isArchived()) {
                throw ArchivedTaskException::forTeamChange($task->getTitle());
            }

            if ($task->getTeam()->getId() !== $currentTeam->getId()) {
                // Moved concurrently: its (new) current team is not locked.
                $connection->rollBack();

                if ($task->getTeam()->getId() === $newTeam->getId()) {
                    throw InvalidTaskTeamException::sameTeam($newTeam->getName());
                }

                return false;
            }

            if ($newTeam->isArchived()) {
                throw InvalidTaskTeamException::archivedTarget($newTeam->getName());
            }
            $type = $this->resolveType($task, $newTeam, $newType);

            $inActiveSprint = $this->occurrences->isInActiveSprint($task);
            if ($inActiveSprint) {
                throw TaskLockedInActiveSprintException::forTask($task->getTitle());
            }
            ClosedTaskLockRule::assertNotLocked($task, $inActiveSprint, $this->occurrences->hasTakenPartInAClosedSprint($task));

            $minimum = $this->tasks->findMinBacklogPosition($newTeam);
            $task->moveToTeam($newTeam, null === $minimum ? 0 : $minimum - 1);
            if ($type !== $task->getType()) {
                $task->reassignType($type);
            }

            $this->entityManager->flush();
            $connection->commit();

            return true;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $exception;
        }
    }

    /** Must be called with the new team row locked: the association cannot vanish afterwards. */
    private function resolveType(Task $task, Team $newTeam, ?TaskType $newType): TaskType
    {
        if (null === $newType) {
            $current = $task->getType();
            if (!$this->associations->isAssociated($newTeam, $current)) {
                throw InvalidTaskTypeException::requiredForTeam($current->getName(), $newTeam->getName());
            }

            return $current;
        }

        $this->entityManager->refresh($newType, LockMode::PESSIMISTIC_READ);
        if ($newType->isDeleted()) {
            throw InvalidTaskTypeException::deleted($newType->getName());
        }
        if (!$this->associations->isAssociated($newTeam, $newType)) {
            throw InvalidTaskTypeException::notAssociated($newType->getName(), $newTeam->getName());
        }

        return $newType;
    }
}
