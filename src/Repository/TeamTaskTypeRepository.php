<?php

namespace App\Repository;

use App\Entity\TaskType;
use App\Entity\Team;
use App\Entity\TeamTaskType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TeamTaskType>
 */
class TeamTaskTypeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TeamTaskType::class);
    }

    /**
     * Types available to the team (soft-deleted ones excluded), ordered by name.
     *
     * @return list<TaskType>
     */
    public function findTypesForTeam(Team $team): array
    {
        /** @var list<TaskType> */
        return $this->getEntityManager()->createQueryBuilder()
            ->select('tt')
            ->from(TaskType::class, 'tt')
            ->innerJoin(TeamTaskType::class, 'a', 'WITH', 'a.taskType = tt')
            ->where('a.team = :team')
            ->andWhere('tt.deletedAt IS NULL')
            ->setParameter('team', $team)
            ->orderBy('tt.name', 'ASC')
            ->addOrderBy('tt.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Associations of the team whose type is not soft-deleted, ordered by type name
     * (types fetched along).
     *
     * @return list<TeamTaskType>
     */
    public function findForTeam(Team $team): array
    {
        /** @var list<TeamTaskType> */
        return $this->createQueryBuilder('a')
            ->addSelect('tt')
            ->innerJoin('a.taskType', 'tt')
            ->where('a.team = :team')
            ->andWhere('tt.deletedAt IS NULL')
            ->setParameter('team', $team)
            ->orderBy('tt.name', 'ASC')
            ->addOrderBy('tt.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Associations of the given teams (types fetched along, soft-deleted ones included, as
     * findOneByTeamAndType()): one query for all the teams.
     *
     * @param list<Team> $teams
     *
     * @return list<TeamTaskType>
     */
    public function findForTeams(array $teams): array
    {
        /** @var list<TeamTaskType> */
        return $this->createQueryBuilder('a')
            ->addSelect('tt')
            ->innerJoin('a.taskType', 'tt')
            ->where('a.team IN (:teams)')
            ->setParameter('teams', $teams)
            ->getQuery()
            ->getResult();
    }

    /**
     * Teams the type is associated with (archived ones included), ordered by name.
     *
     * @return list<Team>
     */
    public function findTeamsForType(TaskType $taskType): array
    {
        /** @var list<Team> */
        return $this->getEntityManager()->createQueryBuilder()
            ->select('t')
            ->from(Team::class, 't')
            ->innerJoin(TeamTaskType::class, 'a', 'WITH', 'a.team = t')
            ->where('a.taskType = :taskType')
            ->setParameter('taskType', $taskType)
            ->orderBy('t.name', 'ASC')
            ->addOrderBy('t.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function isAssociated(Team $team, TaskType $taskType): bool
    {
        return null !== $this->findOneByTeamAndType($team, $taskType);
    }

    public function findOneByTeamAndType(Team $team, TaskType $taskType): ?TeamTaskType
    {
        return $this->findOneBy(['team' => $team, 'taskType' => $taskType]);
    }

    /** Whether the type is associated with at least one team. */
    public function hasAnyTeam(TaskType $taskType): bool
    {
        return null !== $this->findOneBy(['taskType' => $taskType]);
    }

    /**
     * Associations of the type (archived teams included).
     *
     * @return list<TeamTaskType>
     */
    public function findByTaskType(TaskType $taskType): array
    {
        /** @var list<TeamTaskType> */
        return $this->findBy(['taskType' => $taskType]);
    }

    /**
     * Ids of the teams the type is associated with (archived ones included), ascending.
     *
     * @return list<int>
     */
    public function findTeamIdsForType(TaskType $taskType): array
    {
        return array_map('intval', $this->createQueryBuilder('a')
            ->select('IDENTITY(a.team) AS teamId')
            ->where('a.taskType = :taskType')
            ->setParameter('taskType', $taskType)
            ->orderBy('teamId', 'ASC')
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * Associations of the team with their types, rows locked in share mode (SELECT ... FOR
     * SHARE) and refreshed (rules at the moment of the lock). To be called inside a transaction,
     * after the team and task rows.
     *
     * @return list<TeamTaskType> ordered by id
     */
    public function lockForTeam(Team $team): array
    {
        /** @var list<TeamTaskType> */
        return $this->createQueryBuilder('a')
            ->addSelect('tt')
            ->innerJoin('a.taskType', 'tt')
            ->where('a.team = :team')
            ->setParameter('team', $team)
            ->orderBy('a.id', 'ASC')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_READ)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }
}
