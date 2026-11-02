<?php

namespace App\Tests\Integration\PasswordReset;

use App\Entity\PasswordResetToken;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\Mime\Email;

/**
 * Test helpers for password reset tokens:
 * - raw access to the password_reset_token table, bypassing the ORM (checks what is
 *   actually stored, simulates an old creation date);
 * - extraction of the clear token from the reset email.
 */
final class PasswordResetRawRow
{
    /**
     * The token entity whose hash matches this clear token, or null.
     */
    public static function findByToken(EntityManagerInterface $entityManager, string $token): ?PasswordResetToken
    {
        return $entityManager->getRepository(PasswordResetToken::class)->findOneBy(['tokenHash' => hash('sha256', $token)]);
    }

    /**
     * @return array<string, scalar|null>
     */
    public static function fetch(EntityManagerInterface $entityManager, int $id): array
    {
        $metadata = $entityManager->getClassMetadata(PasswordResetToken::class);

        $row = $entityManager->getConnection()->createQueryBuilder()
            ->select('*')
            ->from($metadata->getTableName())
            ->where($metadata->getColumnName('id').' = :id')
            ->setParameter('id', $id)
            ->executeQuery()
            ->fetchAssociative();

        if (false === $row) {
            throw new \RuntimeException('Password reset token row not found.');
        }

        foreach ($row as $column => $value) {
            if (\is_resource($value)) {
                $row[$column] = stream_get_contents($value);
            }
        }

        return $row;
    }

    public static function count(EntityManagerInterface $entityManager): int
    {
        $metadata = $entityManager->getClassMetadata(PasswordResetToken::class);

        return (int) $entityManager->getConnection()->createQueryBuilder()
            ->select('COUNT(*)')
            ->from($metadata->getTableName())
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * Moves the creation date of the token back by this many minutes (directly in the
     * database), then clears the entity manager so no stale entity is served.
     */
    public static function ageBy(EntityManagerInterface $entityManager, int $id, int $minutes): void
    {
        $metadata = $entityManager->getClassMetadata(PasswordResetToken::class);
        $date = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify(\sprintf('-%d minutes', $minutes))
            ->format('Y-m-d H:i:s.uP');

        $updated = $entityManager->getConnection()->createQueryBuilder()
            ->update($metadata->getTableName())
            ->set($metadata->getColumnName('createdAt'), ':date')
            ->where($metadata->getColumnName('id').' = :id')
            ->setParameter('date', $date)
            ->setParameter('id', $id)
            ->executeStatement();

        if (1 !== $updated) {
            throw new \RuntimeException('Password reset token row not updated.');
        }

        $entityManager->clear();
    }

    public static function defaultUri(): string
    {
        $uri = $_SERVER['DEFAULT_URI'] ?? $_ENV['DEFAULT_URI'] ?? getenv('DEFAULT_URI');
        Assert::assertIsString($uri);
        Assert::assertNotSame('', $uri);

        return rtrim($uri, '/');
    }

    /**
     * Extracts the token from the absolute link "<DEFAULT_URI>/reset-password/<token>",
     * which must appear in both the text and the HTML body of the email.
     */
    public static function tokenFrom(Email $email): string
    {
        $pattern = '#'.preg_quote(self::defaultUri().'/reset-password/', '#').'([A-Za-z0-9_-]{43,})#';

        Assert::assertSame(1, preg_match($pattern, (string) $email->getTextBody(), $text), 'The text body must contain the reset link.');
        Assert::assertSame(1, preg_match($pattern, (string) $email->getHtmlBody(), $html), 'The HTML body must contain the reset link.');
        Assert::assertSame($text[1], $html[1], 'Text and HTML bodies must carry the same token.');

        return $text[1];
    }
}
