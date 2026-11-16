<?php

namespace App\Service\Team;

use App\Domain\ConfirmationRequiredException;
use App\Domain\Team\Exception\TeamHasSprintsException;
use App\Domain\Team\Exception\TeamHasTasksException;
use App\Domain\Team\Exception\TeamNeverHadSprintException;
use App\Entity\Developer;
use App\Entity\Team;
use App\Repository\SprintRepository;
use App\Repository\TaskRepository;
use App\Repository\TeamRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Team use cases: single entry point for creating, renaming, deleting, archiving and
 * reactivating teams (API and, later, MCP). Every operation flushes.
 *
 * - Deletion is physical and only allowed for a team that never had a sprint and that no
 *   task (archived ones included) references; memberships and type associations go with it.
 * - Archiving is logical, only for a team that has had at least one sprint (active or
 *   closed) or that has tasks (a team with neither is deleted instead), and deletes nothing. Archiving and reactivating are idempotent.
 */
final class TeamManagement
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly TeamRepository $teams,
        private readonly SprintRepository $sprints,
        private readonly TaskRepository $tasks,
    ) {
    }

    public function find(int $id): ?Team
    {
        return $this->teams->find($id);
    }

    /**
     * @return list<Team> active teams (all teams when $includeArchived), ordered by name
     */
    public function list(bool $includeArchived = false): array
    {
        return $this->teams->findAllOrderedByName($includeArchived);
    }

    /**
     * Whether the team has (or had) at least one sprint, active or closed.
     */
    public function hasHadSprint(Team $team): bool
    {
        return $this->sprints->existsForTeam($team);
    }

    /**
     * Whether at least one task (archived ones included) references the team.
     */
    public function hasTasks(Team $team): bool
    {
        return $this->tasks->existsByTeam($team);
    }

    /**
     * @throws ValidationFailedException when the (trimmed) name is invalid; nothing is saved
     */
    public function create(string $name): Team
    {
        $team = new Team(trim($name));
        $this->validate($team);

        $this->entityManager->persist($team);
        $this->entityManager->flush();

        return $team;
    }

    /**
     * Archived teams can be renamed too (they stay archived).
     *
     * @throws ValidationFailedException when the (trimmed) name is invalid; nothing is changed
     */
    public function rename(Team $team, string $name): void
    {
        $previous = $team->getName();
        $team->rename(trim($name));

        try {
            $this->validate($team);
        } catch (ValidationFailedException $exception) {
            $team->rename($previous);

            throw $exception;
        }

        $this->entityManager->flush();
    }

    /**
     * The team row is locked (SELECT ... FOR UPDATE) while checking, so a sprint or task
     * created concurrently is either seen by the checks or waits for the deletion (and
     * then fails on its foreign key).
     *
     * @throws TeamHasSprintsException when the team has (or had) a sprint (checked first)
     * @throws TeamHasTasksException   when tasks (archived ones included) reference the team
     * @throws ConfirmationRequiredException $confirmed is false (checked after the rules above, before any write)
     */
    public function delete(Team $team, bool $confirmed = true): void
    {
        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the
        // EntityManager on any exception, refusals included.
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $this->entityManager->lock($team, LockMode::PESSIMISTIC_WRITE);

            if ($this->sprints->existsForTeam($team)) {
                throw TeamHasSprintsException::forTeam($team->getName());
            }

            if ($this->tasks->existsByTeam($team)) {
                throw TeamHasTasksException::forTeam($team->getName());
            }

            if (!$confirmed) {
                throw ConfirmationRequiredException::for('delete a team');
            }

            // team_member rows are removed by the ORM (owning side), team_task_type rows
            // by the database (FK ON DELETE CASCADE).
            $this->entityManager->remove($team);
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }

    /**
     * Logical archiving: no cascade, memberships, sprints and tasks are kept. Idempotent.
     *
     * @throws TeamNeverHadSprintException when the team has neither a sprint nor a task (delete it instead)
     */
    public function archive(Team $team): void
    {
        if ($team->isArchived()) {
            return;
        }

        if (!$this->sprints->existsForTeam($team) && !$this->tasks->existsByTeam($team)) {
            throw TeamNeverHadSprintException::forTeam($team->getName());
        }

        $team->archive();

        // Archiving deselects the team for every developer who had it selected (TASK 126); it can be chosen again explicitly in consultation mode (TASK 150).
        $developers = $this->entityManager->getRepository(Developer::class)->findBy(['selectedTeam' => $team]);
        foreach ($developers as $developer) {
            $developer->selectTeam(null);
        }

        $this->entityManager->flush();
    }

    /** Idempotent. */
    public function reactivate(Team $team): void
    {
        $team->reactivate();
        $this->entityManager->flush();
    }

    private function validate(Team $team): void
    {
        $violations = $this->validator->validate($team);
        if (\count($violations) > 0) {
            throw new ValidationFailedException($team, $violations);
        }
    }
}
