<?php

namespace App\Repository;

use App\Entity\TaskType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TaskType>
 */
class TaskTypeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TaskType::class);
    }

    /**
     * Types that are not soft-deleted, ordered by name.
     *
     * @return list<TaskType>
     */
    public function findActive(): array
    {
        /** @var list<TaskType> */
        return $this->createQueryBuilder('tt')
            ->where('tt.deletedAt IS NULL')
            ->orderBy('tt.name', 'ASC')
            ->addOrderBy('tt.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
