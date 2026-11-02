<?php

namespace App\Repository;

use App\Entity\Invitation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Invitation>
 */
class InvitationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Invitation::class);
    }

    /**
     * @param LockMode|null $lockMode e.g. LockMode::PESSIMISTIC_WRITE (SELECT ... FOR UPDATE),
     *                                which requires an active transaction
     */
    public function findPendingByTokenHash(string $tokenHash, ?LockMode $lockMode = null): ?Invitation
    {
        $query = $this->createQueryBuilder('i')
            ->where('i.tokenHash = :tokenHash')
            ->andWhere('i.consumedAt IS NULL')
            ->andWhere('i.invalidatedAt IS NULL')
            ->setParameter('tokenHash', $tokenHash)
            ->getQuery();

        if (null !== $lockMode) {
            $query->setLockMode($lockMode);
        }

        return $query->getOneOrNullResult();
    }

    /**
     * @param string $email already normalized, see Invitation::normalizeEmail()
     *
     * @return list<Invitation>
     */
    public function findPendingByEmail(string $email): array
    {
        return $this->createQueryBuilder('i')
            ->where('i.email = :email')
            ->andWhere('i.consumedAt IS NULL')
            ->andWhere('i.invalidatedAt IS NULL')
            ->setParameter('email', $email)
            ->getQuery()
            ->getResult();
    }
}
