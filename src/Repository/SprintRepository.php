<?php

namespace App\Repository;

use App\Entity\Sprint;
use App\Entity\Team;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Sprint>
 */
class SprintRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Sprint::class);
    }

    /**
     * The team's active sprint (at most one, enforced by the database), if any.
     */
    public function findActiveForTeam(Team $team): ?Sprint
    {
        return $this->createQueryBuilder('sprint')
            ->where('sprint.team = :team')
            ->andWhere('sprint.endedAt IS NULL')
            ->setParameter('team', $team)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Ids of the teams that have an active sprint.
     *
     * @return list<int>
     */
    public function findTeamIdsWithActiveSprint(): array
    {
        return array_map(intval(...), $this->createQueryBuilder('sprint')
            ->select('IDENTITY(sprint.team)')
            ->where('sprint.endedAt IS NULL')
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * Whether the team has (or had) at least one sprint, active or closed.
     */
    public function existsForTeam(Team $team): bool
    {
        return null !== $this->createQueryBuilder('sprint')
            ->select('sprint.id')
            ->where('sprint.team = :team')
            ->setParameter('team', $team)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The team's closed sprints, most recently closed first (endedAt DESC, then id DESC), at most
     * $limit.
     *
     * @return list<Sprint>
     */
    public function findLastClosedForTeam(Team $team, int $limit): array
    {
        return $this->createQueryBuilder('sprint')
            ->where('sprint.team = :team')
            ->andWhere('sprint.endedAt IS NOT NULL')
            ->setParameter('team', $team)
            ->orderBy('sprint.endedAt', 'DESC')
            ->addOrderBy('sprint.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Every closed sprint of the team, most recently closed first (endedAt DESC, then id DESC).
     *
     * @return list<Sprint>
     */
    public function findClosedForTeam(Team $team): array
    {
        return $this->createQueryBuilder('sprint')
            ->where('sprint.team = :team')
            ->andWhere('sprint.endedAt IS NOT NULL')
            ->setParameter('team', $team)
            ->orderBy('sprint.endedAt', 'DESC')
            ->addOrderBy('sprint.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * The team's highest sprint number (active or closed sprints), 0 when it has none.
     */
    public function findMaxNumberForTeam(Team $team): int
    {
        return (int) $this->createQueryBuilder('sprint')
            ->select('COALESCE(MAX(sprint.number), 0)')
            ->where('sprint.team = :team')
            ->setParameter('team', $team)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
