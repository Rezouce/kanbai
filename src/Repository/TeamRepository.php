<?php

namespace App\Repository;

use App\Entity\Developer;
use App\Entity\Team;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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
     * Teams the developer belongs to (archived ones included), ordered by name.
     *
     * Uses MEMBER OF rather than a filtering join so each returned team keeps all its members.
     *
     * @return list<Team>
     */
    public function findByMember(Developer $developer): array
    {
        /** @var list<Team> */
        return $this->createQueryBuilder('t')
            ->where(':developer MEMBER OF t.members')
            ->setParameter('developer', $developer)
            ->orderBy('t.name', 'ASC')
            ->addOrderBy('t.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
