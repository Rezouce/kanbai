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
}
