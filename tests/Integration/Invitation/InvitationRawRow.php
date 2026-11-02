<?php

namespace App\Tests\Integration\Invitation;

use App\Entity\Invitation;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Raw access to the invitation table, bypassing the ORM: checks what is actually
 * stored, and simulates states this task does not produce itself (consumption is
 * TASK 014, an old creation date cannot be obtained otherwise).
 */
final class InvitationRawRow
{
    /**
     * @return array<string, scalar|null>
     */
    public static function fetch(EntityManagerInterface $entityManager, int $id): array
    {
        $metadata = $entityManager->getClassMetadata(Invitation::class);

        $row = $entityManager->getConnection()->createQueryBuilder()
            ->select('*')
            ->from($metadata->getTableName())
            ->where($metadata->getColumnName('id').' = :id')
            ->setParameter('id', $id)
            ->executeQuery()
            ->fetchAssociative();

        if (false === $row) {
            throw new \RuntimeException('Invitation row not found.');
        }

        foreach ($row as $column => $value) {
            if (\is_resource($value)) {
                $row[$column] = stream_get_contents($value);
            }
        }

        return $row;
    }

    /**
     * Sets a date field (e.g. "consumedAt", "createdAt") directly in the database,
     * then clears the entity manager so no stale entity is served from the identity map.
     */
    public static function setDate(EntityManagerInterface $entityManager, int $id, string $field, string $utcDate): void
    {
        $metadata = $entityManager->getClassMetadata(Invitation::class);

        $updated = $entityManager->getConnection()->createQueryBuilder()
            ->update($metadata->getTableName())
            ->set($metadata->getColumnName($field), ':date')
            ->where($metadata->getColumnName('id').' = :id')
            ->setParameter('date', $utcDate)
            ->setParameter('id', $id)
            ->executeStatement();

        if (1 !== $updated) {
            throw new \RuntimeException('Invitation row not updated.');
        }

        $entityManager->clear();
    }
}
