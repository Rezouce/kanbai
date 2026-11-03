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
     * Whether the task takes part in a sprint that is not closed (endedAt null); a task whose
     * sprints are all closed is back in the backlog.
     */
    public function isInActiveSprint(Task $task): bool
    {
        $found = $this->createQueryBuilder('occurrence')
            ->select('1')
            ->innerJoin('occurrence.sprint', 'sprint')
            ->where('occurrence.task = :task')
            ->andWhere('sprint.endedAt IS NULL')
            ->setParameter('task', $task)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return null !== $found;
    }

    /**
     * Ids of the given tasks that take part in a sprint not closed (batch variant of
     * isInActiveSprint(), one query), as a set keyed by task id.
     *
     * @param list<Task> $tasks
     *
     * @return array<int, true>
     */
    public function findTaskIdsInActiveSprint(array $tasks): array
    {
        if ([] === $tasks) {
            return [];
        }

        $ids = $this->createQueryBuilder('occurrence')
            ->select('DISTINCT IDENTITY(occurrence.task) AS taskId')
            ->innerJoin('occurrence.sprint', 'sprint')
            ->where('occurrence.task IN (:tasks)')
            ->andWhere('sprint.endedAt IS NULL')
            ->setParameter('tasks', $tasks)
            ->getQuery()
            ->getSingleColumnResult();

        $set = [];
        foreach ($ids as $id) {
            $set[(int) $id] = true;
        }

        return $set;
    }

    /**
     * Whether the task has ever taken part in a sprint (active or closed): such a task is
     * archived instead of physically deleted (TASK 034).
     */
    public function hasParticipatedInASprint(Task $task): bool
    {
        $found = $this->createQueryBuilder('occurrence')
            ->select('1')
            ->where('occurrence.task = :task')
            ->setParameter('task', $task)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return null !== $found;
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
