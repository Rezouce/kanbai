<?php

namespace App\Repository;

use App\Entity\Developer;
use App\Entity\Team;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Team>
 */
class TeamRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Team::class);
    }

    /**
     * Teams the developer belongs to (archived ones included unless $includeArchived is false), ordered by name.
     *
     * Uses MEMBER OF rather than a filtering join so each returned team keeps all its members.
     *
     * @return list<Team>
     */
    public function findByMember(Developer $developer, bool $includeArchived = true): array
    {
        $queryBuilder = $this->createQueryBuilder('t')
            ->where(':developer MEMBER OF t.members')
            ->setParameter('developer', $developer)
            ->orderBy('t.name', 'ASC')
            ->addOrderBy('t.id', 'ASC');
        if (!$includeArchived) {
            $queryBuilder->andWhere('t.archived = false');
        }

        /** @var list<Team> */
        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * Whether the developer is a member of the team, read from the database (never from the
     * possibly stale members collection of a loaded team): for checks run under the team row lock.
     */
    public function isMember(Team $team, Developer $developer): bool
    {
        $found = $this->createQueryBuilder('t')
            ->select('1')
            ->where('t = :team')
            ->andWhere(':developer MEMBER OF t.members')
            ->setParameter('team', $team)
            ->setParameter('developer', $developer)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return null !== $found;
    }

    /**
     * Teams ordered by name; archived ones only when asked.
     *
     * @return list<Team>
     */
    public function findAllOrderedByName(bool $includeArchived = false): array
    {
        $queryBuilder = $this->createQueryBuilder('t')
            ->orderBy('t.name', 'ASC')
            ->addOrderBy('t.id', 'ASC');
        if (!$includeArchived) {
            $queryBuilder->where('t.archived = false');
        }

        /** @var list<Team> */
        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * Locks the rows of the given teams (SELECT ... FOR UPDATE) in ascending id order, the
     * order every multi-team lock must follow to avoid deadlocks. The returned (and already
     * loaded) instances are refreshed: their state is the committed one at the moment of the lock.
     *
     * @param list<int> $ids
     *
     * @return list<Team> ordered by id
     */
    public function lockByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<Team> */
        return $this->createQueryBuilder('t')
            ->where('t.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('t.id', 'ASC')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            // The state at the moment of the lock (`archived`...), not what the caller read earlier.
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }
}
