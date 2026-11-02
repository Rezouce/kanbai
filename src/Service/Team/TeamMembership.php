<?php

namespace App\Service\Team;

use App\Entity\Developer;
use App\Entity\Team;
use App\Repository\DeveloperRepository;
use App\Repository\TeamRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Team membership use cases (API and, later, MCP). Any developer may change anyone's
 * memberships in any team, archived teams and deactivated developers included. Every
 * change flushes and is idempotent.
 *
 * Only the `team_member` row changes: tasks, assignments, approvals, blockages, sprints
 * and sprint occurrences are never touched (membership is informative only).
 *
 * Concurrency: each change runs in a transaction that locks the team row
 * (SELECT ... FOR UPDATE through EntityManager::refresh()), which also reloads the
 * members from the database. Two concurrent adds of the same developer are therefore
 * serialized: the second one sees the row inserted by the first and does nothing,
 * instead of failing on the `team_member` primary key. Pending (unflushed) changes of
 * the team entity itself are discarded by the refresh.
 */
final class TeamMembership
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TeamRepository $teams,
        private readonly DeveloperRepository $developers,
    ) {
    }

    /**
     * @return list<Developer> members of the team (deactivated ones included), ordered by name
     */
    public function members(Team $team): array
    {
        return $this->developers->findMembersOf($team);
    }

    /**
     * @return list<Team> teams of the developer (archived ones included), ordered by name
     */
    public function teamsOf(Developer $developer): array
    {
        return $this->teams->findByMember($developer);
    }

    /** Idempotent: adding an existing member does nothing. */
    public function add(Team $team, Developer $developer): void
    {
        $this->change($team, static fn () => $team->addMember($developer));
    }

    /** No-op when the developer is not a member; other memberships are kept. */
    public function remove(Team $team, Developer $developer): void
    {
        $this->change($team, static fn () => $team->removeMember($developer));
    }

    private function change(Team $team, \Closure $change): void
    {
        // Explicit DBAL transaction rather than wrapInTransaction(), which closes the
        // EntityManager on any exception.
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            // Locks the team row and replaces the members collection by a fresh one.
            $this->entityManager->refresh($team, LockMode::PESSIMISTIC_WRITE);
            $change();
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }
}
