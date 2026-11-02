<?php

namespace App\Repository;

use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SprintOccurrence>
 */
class SprintOccurrenceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SprintOccurrence::class);
    }

    /**
     * All occurrences of the sprint, in the order the tasks entered it.
     *
     * @return list<SprintOccurrence>
     */
    public function findBySprint(Sprint $sprint): array
    {
        return $this->createQueryBuilder('occurrence')
            ->where('occurrence.sprint = :sprint')
            ->setParameter('sprint', $sprint)
            ->orderBy('occurrence.addedAt', 'ASC')
            ->addOrderBy('occurrence.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Occurrences added after the sprint started ("Not planned"), in the order they were added.
     *
     * @return list<SprintOccurrence>
     */
    public function findNotPlanned(Sprint $sprint): array
    {
        return $this->createQueryBuilder('occurrence')
            ->where('occurrence.sprint = :sprint')
            ->andWhere('occurrence.addedAfterStart = true')
            ->setParameter('sprint', $sprint)
            ->orderBy('occurrence.addedAt', 'ASC')
            ->addOrderBy('occurrence.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Every participation of the task, in sprint chronological order.
     *
     * @return list<SprintOccurrence>
     */
    public function findByTask(Task $task): array
    {
        return $this->createQueryBuilder('occurrence')
            ->innerJoin('occurrence.sprint', 'sprint')
            ->addSelect('sprint')
            ->where('occurrence.task = :task')
            ->setParameter('task', $task)
            ->orderBy('sprint.startedAt', 'ASC')
            ->addOrderBy('sprint.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
