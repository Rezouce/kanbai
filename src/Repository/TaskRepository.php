<?php

namespace App\Repository;

use App\Domain\Task\Exception\TaskNotFoundException;
use App\Domain\Task\TaskStatus;
use App\Dto\TaskFilters;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Task;
use App\Entity\TaskAssignment;
use App\Entity\TaskType;
use App\Entity\Team;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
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

    /** Number of tasks (every team and status, archived ones included) using the given type. */
    public function countByType(TaskType $taskType): int
    {
        return (int) $this->createQueryBuilder('task')
            ->select('COUNT(task.id)')
            ->where('task.type = :type')
            ->setParameter('type', $taskType)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Tasks (every team and status, archived ones included) using the given type, ordered by id.
     *
     * @return list<Task>
     */
    public function findByType(TaskType $taskType): array
    {
        /** @var list<Task> */
        return $this->createQueryBuilder('task')
            ->where('task.type = :type')
            ->setParameter('type', $taskType)
            ->orderBy('task.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Number of tasks (all statuses, archived ones included) of the given type, by team id
     * (only teams having at least one), ascending team id.
     *
     * @return array<int, int>
     */
    public function countByTeamForType(TaskType $taskType): array
    {
        $counts = [];
        /** @var list<array{teamId: int|string, taskCount: int|string}> $rows */
        $rows = $this->createQueryBuilder('task')
            ->select('IDENTITY(task.team) AS teamId', 'COUNT(task.id) AS taskCount')
            ->where('task.type = :type')
            ->setParameter('type', $taskType)
            ->groupBy('teamId')
            ->orderBy('teamId', 'ASC')
            ->getQuery()
            ->getArrayResult();
        foreach ($rows as $row) {
            $counts[(int) $row['teamId']] = (int) $row['taskCount'];
        }

        return $counts;
    }

    /**
     * Ids of the teams having tasks (archived ones included) of the given type, ascending.
     *
     * @return list<int>
     */
    public function findTeamIdsByType(TaskType $taskType): array
    {
        return array_map('intval', $this->createQueryBuilder('task')
            ->select('DISTINCT IDENTITY(task.team) AS teamId')
            ->where('task.type = :type')
            ->setParameter('type', $taskType)
            ->orderBy('teamId', 'ASC')
            ->getQuery()
            ->getSingleColumnResult());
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
     * Smallest backlog position among the non-archived tasks of the team (every status), null
     * when it has none. The backlog is ordered by position ASC: the top task has the minimum.
     * Callers deriving a new position from it must hold the team row lock.
     */
    public function findMinBacklogPosition(Team $team): ?int
    {
        $minimum = $this->createQueryBuilder('task')
            ->select('MIN(task.backlogPosition)')
            ->where('task.team = :team')
            ->andWhere('task.archivedAt IS NULL')
            ->setParameter('team', $team)
            ->getQuery()
            ->getSingleScalarResult();

        return null === $minimum ? null : (int) $minimum;
    }

    /**
     * Non-archived tasks of the sprint, Done included, filtered by the Kanban query, in backlog
     * order (backlogPosition ASC, then id ASC). Each parameter ORs its values; parameters are ANDed.
     *
     * @return list<Task>
     */
    public function findKanbanTasks(Sprint $sprint, TaskFilters $query): array
    {
        $queryBuilder = $this->createQueryBuilder('task')
            ->innerJoin(SprintOccurrence::class, 'occurrence', 'WITH', 'occurrence.task = task')
            ->where('occurrence.sprint = :sprint')
            ->andWhere('task.archivedAt IS NULL')
            ->setParameter('sprint', $sprint)
            ->orderBy('task.backlogPosition', 'ASC')
            ->addOrderBy('task.id', 'ASC');

        $this->applyFilters($queryBuilder, $query);

        /** @var list<Task> */
        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * Tasks available for an agent in the given teams: To do, not archived, not blocked, without
     * assignee, planned in the active (not closed) sprint of their team. In backlog order
     * (backlogPosition ASC, then id ASC).
     *
     * @param list<Team> $teams
     *
     * @return list<Task>
     */
    public function findAvailableInActiveSprints(array $teams): array
    {
        if ([] === $teams) {
            return [];
        }

        /** @var list<Task> */
        return $this->createQueryBuilder('task')
            ->where('task.team IN (:teams)')
            // A subquery rather than a join: DISTINCT is not possible on the json columns of Task.
            ->andWhere('EXISTS (SELECT 1 FROM '.SprintOccurrence::class.' occurrence JOIN occurrence.sprint sprint WHERE occurrence.task = task AND sprint.team = task.team AND sprint.endedAt IS NULL)')
            ->andWhere('task.status = :todo')
            ->andWhere('task.archivedAt IS NULL')
            ->andWhere('task.blocked = false')
            ->andWhere('NOT EXISTS (SELECT 1 FROM '.TaskAssignment::class.' assignment WHERE assignment.task = task)')
            ->setParameter('teams', $teams)
            ->setParameter('todo', TaskStatus::ToDo)
            ->orderBy('task.backlogPosition', 'ASC')
            ->addOrderBy('task.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Restricts a query on the "task" alias with the filters: each parameter ORs its values,
     * parameters are ANDed, an empty list adds nothing. The order is never touched.
     */
    private function applyFilters(QueryBuilder $queryBuilder, TaskFilters $filters): void
    {
        if ([] !== $filters->projectIds) {
            $queryBuilder->andWhere('task.project IN (:projects)')->setParameter('projects', $filters->projectIds);
        }
        if ([] !== $filters->typeIds) {
            $queryBuilder->andWhere('task.type IN (:types)')->setParameter('types', $filters->typeIds);
        }
        if ([] !== $filters->teamIds) {
            $queryBuilder->andWhere('task.team IN (:teams)')->setParameter('teams', $filters->teamIds);
        }
        if ([] !== $filters->statuses) {
            $queryBuilder->andWhere('task.status IN (:statuses)')->setParameter('statuses', $filters->statuses);
        }
        if ([] !== $filters->assigneeIds) {
            // A subquery rather than a join: a task assigned to several of the given developers
            // must still be listed once.
            $queryBuilder
                ->andWhere('task.id IN (SELECT IDENTITY(assignment.task) FROM '.TaskAssignment::class.' assignment WHERE IDENTITY(assignment.developer) IN (:assignees))')
                ->setParameter('assignees', $filters->assigneeIds);
        }
    }

    /**
     * Non-archived tasks of the team in backlog order (backlogPosition ASC, then id ASC: the
     * first is the top); Done tasks only when $includeDone (a status filter does not override it),
     * restricted by the filters.
     *
     * @return list<Task>
     */
    public function findBacklogOfTeam(Team $team, bool $includeDone, TaskFilters $filters = new TaskFilters()): array
    {
        // The to-one associations read to shape each task are fetched in the same query.
        $queryBuilder = $this->createQueryBuilder('task')
            ->addSelect('project', 'type', 'creator')
            ->join('task.project', 'project')
            ->join('task.type', 'type')
            ->join('task.creator', 'creator')
            ->where('task.team = :team')
            ->andWhere('task.archivedAt IS NULL')
            ->setParameter('team', $team)
            ->orderBy('task.backlogPosition', 'ASC')
            ->addOrderBy('task.id', 'ASC');
        if (!$includeDone) {
            $queryBuilder->andWhere('task.status <> :done')->setParameter('done', TaskStatus::Done);
        }
        $this->applyFilters($queryBuilder, $filters);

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

    /**
     * Loads the approvals of the given tasks in one query, so that reading them does not
     * cost one query per task. Collections already initialized (possibly with unflushed
     * changes) are left as they are.
     *
     * @param list<Task> $tasks
     */
    public function initializeApprovals(array $tasks): void
    {
        $this->createQueryBuilder('t')
            ->select('t', 'a')
            ->leftJoin('t.approvals', 'a')
            ->where('t IN (:tasks)')
            ->setParameter('tasks', $tasks)
            ->getQuery()
            ->getResult();
    }

    /**
     * Loads the assignments of the given tasks, with their developers, in one query (same
     * contract as initializeApprovals()).
     *
     * @param list<Task> $tasks
     */
    public function initializeAssignments(array $tasks): void
    {
        $this->createQueryBuilder('t')
            ->select('t', 'a', 'd')
            ->leftJoin('t.assignments', 'a')
            ->leftJoin('a.developer', 'd')
            ->where('t IN (:tasks)')
            ->setParameter('tasks', $tasks)
            ->getQuery()
            ->getResult();
    }

    /**
     * Locks the rows of the given tasks (SELECT ... FOR UPDATE) in ascending id order and
     * refreshes them (state at the moment of the lock). To be called inside a transaction, after
     * the team rows (TeamRepository::lockByIds()).
     *
     * @param list<int> $ids
     *
     * @return list<Task> ordered by id; unknown ids are missing
     */
    public function lockByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<Task> */
        return $this->createQueryBuilder('task')
            ->where('task.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('task.id', 'ASC')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    /**
     * Locks and refreshes one task (see lockByIds()).
     *
     * @throws TaskNotFoundException the row does not exist (anymore): deleted meanwhile
     */
    public function lockById(?int $id): Task
    {
        if (null === $id) {
            throw TaskNotFoundException::forId(null);
        }

        return $this->lockByIds([$id])[0] ?? throw TaskNotFoundException::forId($id);
    }
}
