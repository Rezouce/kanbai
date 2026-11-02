<?php

namespace App\Repository;

use App\Entity\Developer;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Developer>
 */
class DeveloperRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Developer::class);
    }

    /**
     * @param string $email already normalized (trimmed, lower-cased), see Developer::__construct()
     */
    public function findOneByEmail(string $email): ?Developer
    {
        return $this->findOneBy(['email' => $email]);
    }

    public function findActiveOneByMcpTokenHash(string $tokenHash): ?Developer
    {
        return $this->findOneBy(['mcpTokenHash' => $tokenHash, 'active' => true]);
    }
}
