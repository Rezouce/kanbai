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

    /** Null for unknown and soft-deleted types. */
    public function findActiveById(int $id): ?TaskType
    {
        return $this->findOneBy(['id' => $id, 'deletedAt' => null]);
    }

    /**
     * Whether a non-deleted type other than $except is named $name, case-insensitively.
     */
    public function isNameUsedByActiveType(string $name, ?TaskType $except = null): bool
    {
        $queryBuilder = $this->createQueryBuilder('tt')
            ->select('tt.id')
            ->where('tt.deletedAt IS NULL')
            ->andWhere('LOWER(tt.name) = LOWER(:name)')
            ->setParameter('name', $name)
            ->setMaxResults(1);
        if (null !== $except?->getId()) {
            $queryBuilder->andWhere('tt.id <> :except')->setParameter('except', $except->getId());
        }

        return null !== $queryBuilder->getQuery()->getOneOrNullResult();
    }
}
