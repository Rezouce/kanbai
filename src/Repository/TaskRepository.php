<?php

namespace App\Repository;

use App\Entity\Task;
use App\Entity\TaskType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Task>
 */
class TaskRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Task::class);
    }

    /**
     * Whether at least one task (archived ones included) references the given type.
     */
    public function existsByType(TaskType $taskType): bool
    {
        return null !== $this->createQueryBuilder('task')
            ->select('task.id')
            ->where('task.type = :type')
            ->setParameter('type', $taskType)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
