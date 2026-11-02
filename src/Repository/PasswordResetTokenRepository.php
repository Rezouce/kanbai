<?php

namespace App\Repository;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Entity\Developer;
use App\Entity\PasswordResetToken;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PasswordResetToken>
 */
class PasswordResetTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PasswordResetToken::class);
    }

    /**
     * The usable token with this hash: neither used nor invalidated, not expired, and
     * belonging to an active developer.
     *
     * @param LockMode|null $lockMode e.g. LockMode::PESSIMISTIC_WRITE (SELECT ... FOR UPDATE),
     *                                which requires an active transaction
     */
    public function findUsableByTokenHash(string $tokenHash, ?LockMode $lockMode = null): ?PasswordResetToken
    {
        $query = $this->createQueryBuilder('t')
            ->innerJoin('t.developer', 'd')
            ->where('t.tokenHash = :tokenHash')
            ->andWhere('t.usedAt IS NULL')
            ->andWhere('t.invalidatedAt IS NULL')
            ->andWhere('t.createdAt > :oldest')
            ->andWhere('d.active = true')
            ->setParameter('tokenHash', $tokenHash)
            ->setParameter('oldest', PasswordResetToken::oldestUsableCreation(), UtcDateTimeImmutableMicroType::NAME)
            ->getQuery();

        if (null !== $lockMode) {
            $query->setLockMode($lockMode);
        }

        return $query->getOneOrNullResult();
    }

    /**
     * @return list<PasswordResetToken> the developer's tokens neither used nor invalidated (expired ones included)
     */
    public function findPendingByDeveloper(Developer $developer): array
    {
        return $this->createQueryBuilder('t')
            ->where('t.developer = :developer')
            ->andWhere('t.usedAt IS NULL')
            ->andWhere('t.invalidatedAt IS NULL')
            ->setParameter('developer', $developer)
            ->getQuery()
            ->getResult();
    }
}
