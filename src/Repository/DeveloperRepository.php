<?php

namespace App\Repository;

use App\Entity\Developer;
use App\Entity\Team;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;

/**
 * @extends ServiceEntityRepository<Developer>
 */
class DeveloperRepository extends ServiceEntityRepository implements UserLoaderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Developer::class);
    }

    /**
     * Whether the developer is active in the database right now, read as a scalar on the current
     * connection (inside the caller's transaction when there is one). The entity in memory may be
     * stale (deactivated by a concurrent request since it was loaded, e.g. the authenticated user
     * of an MCP request); false for an unknown id.
     */
    public function isActive(int $id): bool
    {
        $connection = $this->getEntityManager()->getConnection();
        $table = $this->getEntityManager()->getClassMetadata(Developer::class)->getTableName();

        return true === (bool) $connection->fetchOne(\sprintf('SELECT active FROM %s WHERE id = ?', $connection->quoteSingleIdentifier($table)), [$id]);
    }

    /**
     * @param string $email already normalized (trimmed, lower-cased), see Developer::__construct()
     */
    public function findOneByEmail(string $email): ?Developer
    {
        return $this->findOneBy(['email' => $email]);
    }

    /**
     * Security user loading (entity provider "developers", json_login): the email
     * typed at login is normalized like Developer::__construct() does.
     */
    public function loadUserByIdentifier(string $identifier): ?Developer
    {
        return $this->findOneByEmail(mb_strtolower(trim($identifier)));
    }

    /**
     * @return list<Developer> every developer (deactivated ones included when
     *                         $includeInactive), ordered by name then id
     */
    public function findAllOrderedByName(bool $includeInactive = true): array
    {
        $queryBuilder = $this->createQueryBuilder('d')
            ->orderBy('d.name', 'ASC')
            ->addOrderBy('d.id', 'ASC');
        if (!$includeInactive) {
            $queryBuilder->where('d.active = true');
        }

        /** @var list<Developer> */
        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * @return list<Developer> members of the team (deactivated ones included), ordered by
     *                         name then id
     */
    public function findMembersOf(Team $team): array
    {
        /** @var list<Developer> */
        return $this->createQueryBuilder('d')
            ->innerJoin(Team::class, 't', Join::WITH, 't = :team AND d MEMBER OF t.members')
            ->setParameter('team', $team)
            ->orderBy('d.name', 'ASC')
            ->addOrderBy('d.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findActiveOneByMcpTokenHash(string $tokenHash): ?Developer
    {
        return $this->findOneBy(['mcpTokenHash' => $tokenHash, 'active' => true]);
    }
}
