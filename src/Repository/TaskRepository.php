<?php

namespace App\Repository;

use App\Domain\Task\TaskStatus;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\TaskType;
use App\Entity\Team;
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

    /**
     * Whether at least one task (archived ones included) references the given team.
     */
    public function existsByTeam(Team $team): bool
    {
        return null !== $this->createQueryBuilder('task')
            ->select('task.id')
            ->where('task.team = :team')
            ->setParameter('team', $team)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Whether at least one task of the team (archived ones included) uses the given type.
     */
    public function existsByTeamAndType(Team $team, TaskType $taskType): bool
    {
        return null !== $this->createQueryBuilder('task')
            ->select('task.id')
            ->where('task.team = :team')
            ->andWhere('task.type = :type')
            ->setParameter('team', $team)
            ->setParameter('type', $taskType)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Tasks of the team (archived ones included) using the given type, ordered by id;
     * Done tasks only when $includeDone.
     *
     * @return list<Task>
     */
    public function findByTeamAndType(Team $team, TaskType $taskType, bool $includeDone): array
    {
        $queryBuilder = $this->createQueryBuilder('task')
            ->where('task.team = :team')
            ->andWhere('task.type = :type')
            ->setParameter('team', $team)
            ->setParameter('type', $taskType)
            ->orderBy('task.id', 'ASC');
        if (!$includeDone) {
            $queryBuilder->andWhere('task.status <> :done')->setParameter('done', TaskStatus::Done);
        }

        /** @var list<Task> */
        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * Whether at least one task (archived ones included) references the given project.
     */
    public function existsByProject(Project $project): bool
    {
        return null !== $this->createQueryBuilder('task')
            ->select('task.id')
            ->where('task.project = :project')
            ->setParameter('project', $project)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
