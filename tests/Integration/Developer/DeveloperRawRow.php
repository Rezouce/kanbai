<?php

namespace App\Tests\Integration\Developer;

use App\Entity\Developer;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads the raw database row of a Developer, bypassing the ORM, so tests can
 * check what is actually stored (e.g. that no secret is stored in clear).
 */
final class DeveloperRawRow
{
    /**
     * @return array<string, scalar|null>
     */
    public static function fetch(EntityManagerInterface $entityManager, Developer $developer): array
    {
        $metadata = $entityManager->getClassMetadata(Developer::class);

        $row = $entityManager->getConnection()->createQueryBuilder()
            ->select('*')
            ->from($metadata->getTableName())
            ->where($metadata->getColumnName('id').' = :id')
            ->setParameter('id', $developer->getId())
            ->executeQuery()
            ->fetchAssociative();

        if (false === $row) {
            throw new \RuntimeException('Developer row not found.');
        }

        foreach ($row as $column => $value) {
            if (\is_resource($value)) {
                $row[$column] = stream_get_contents($value);
            }
        }

        return $row;
    }
}
