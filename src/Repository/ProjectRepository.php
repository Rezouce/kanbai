<?php

namespace App\Repository;

use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Project>
 */
class ProjectRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Project::class);
    }

    /**
     * Non-archived projects, ordered by name.
     *
     * @return list<Project>
     */
    public function findActive(): array
    {
        return $this->findBy(['archived' => false], ['name' => 'ASC']);
    }

    /**
     * Projects ordered by name; archived ones only when asked.
     *
     * @return list<Project>
     */
    public function findAllOrderedByName(bool $includeArchived = false): array
    {
        $queryBuilder = $this->createQueryBuilder('p')
            ->orderBy('p.name', 'ASC')
            ->addOrderBy('p.id', 'ASC');
        if (!$includeArchived) {
            $queryBuilder->where('p.archived = false');
        }

        /** @var list<Project> */
        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * Projects whose name contains $fragment case-insensitively (LIKE wildcards taken
     * literally), ordered by name, at most $limit; archived ones only when asked.
     *
     * @return list<Project>
     */
    public function searchByName(string $fragment, int $limit, bool $includeArchived = false): array
    {
        $pattern = '%'.strtr($fragment, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        $queryBuilder = $this->createQueryBuilder('p')
            ->where("LOWER(p.name) LIKE LOWER(:pattern) ESCAPE '!'")
            ->setParameter('pattern', $pattern)
            ->orderBy('p.name', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->setMaxResults($limit);
        if (!$includeArchived) {
            $queryBuilder->andWhere('p.archived = false');
        }

        /** @var list<Project> */
        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * The project (archived ones included) with this name, compared with the same LOWER() as
     * the unique index on LOWER(name), so at most one.
     */
    public function findOneByNameCaseInsensitive(string $name): ?Project
    {
        /** @var Project|null */
        return $this->createQueryBuilder('p')
            ->where('LOWER(p.name) = LOWER(:name)')
            ->setParameter('name', $name)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Whether another project (archived ones included) has this name, compared with the
     * same LOWER() as the unique index on LOWER(name).
     */
    public function isNameUsed(string $name, ?Project $except = null): bool
    {
        $queryBuilder = $this->createQueryBuilder('p')
            ->select('p.id')
            ->where('LOWER(p.name) = LOWER(:name)')
            ->setParameter('name', $name)
            ->setMaxResults(1);
        if (null !== $except?->getId()) {
            $queryBuilder->andWhere('p.id <> :except')->setParameter('except', $except->getId());
        }

        return null !== $queryBuilder->getQuery()->getOneOrNullResult();
    }

    /**
     * Locks and refreshes one project (state at the moment of the lock: `archived` included), or
     * returns null when the row does not exist (anymore). To be called inside a transaction.
     * PESSIMISTIC_READ (FOR SHARE) is enough to keep the project alive and unarchived against
     * writers that take PESSIMISTIC_WRITE (ProjectManagement::delete() / archive()).
     * EntityManager::refresh() would leave a stale entity when the row is gone.
     */
    public function lockById(int $id, LockMode $mode = LockMode::PESSIMISTIC_READ): ?Project
    {
        /** @var Project|null */
        return $this->createQueryBuilder('p')
            ->where('p.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->setLockMode($mode)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }
}
