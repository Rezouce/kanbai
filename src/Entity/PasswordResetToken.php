<?php

namespace App\Entity;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Repository\PasswordResetTokenRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A single-use password reset link issued to a developer (TASK 015).
 * Created only through App\Service\PasswordReset\PasswordResetRequester.
 *
 * - The token is never stored in clear: only its SHA-256 (hex) hash, used for the lookup.
 * - Usable = neither used (password replaced) nor invalidated (replaced by a newer request)
 *   and created less than LIFETIME ago.
 * - Deleted with its developer (ON DELETE CASCADE).
 */
#[ORM\Entity(repositoryClass: PasswordResetTokenRepository::class)]
#[ORM\Table(name: 'password_reset_token')]
#[ORM\UniqueConstraint(name: 'uniq_password_reset_token_hash', columns: ['token_hash'])]
class PasswordResetToken
{
    /** Validity of a reset link, from its creation (DateTimeImmutable::modify() format). */
    public const string LIFETIME = '1 hour';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Developer::class)]
    #[ORM\JoinColumn(name: 'developer_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Developer $developer;

    /** SHA-256 (hex) of the reset token. */
    #[ORM\Column(length: 64)]
    private string $tokenHash;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME, nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME, nullable: true)]
    private ?\DateTimeImmutable $invalidatedAt = null;

    public function __construct(Developer $developer, string $tokenHash)
    {
        $this->developer = $developer;
        $this->tokenHash = $tokenHash;
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * Oldest creation date of a token still usable at $now.
     */
    public static function oldestUsableCreation(?\DateTimeImmutable $now = null): \DateTimeImmutable
    {
        return ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-'.self::LIFETIME);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDeveloper(): Developer
    {
        return $this->developer;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUsedAt(): ?\DateTimeImmutable
    {
        return $this->usedAt;
    }

    public function getInvalidatedAt(): ?\DateTimeImmutable
    {
        return $this->invalidatedAt;
    }

    /**
     * Neither used nor invalidated (expiry not considered).
     */
    public function isPending(): bool
    {
        return null === $this->usedAt && null === $this->invalidatedAt;
    }

    public function isUsable(?\DateTimeImmutable $now = null): bool
    {
        return $this->isPending() && $this->createdAt > self::oldestUsableCreation($now);
    }

    /**
     * Kills the link (a newer request replaces this one). No effect if no longer pending.
     */
    public function invalidate(): void
    {
        if ($this->isPending()) {
            $this->invalidatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        }
    }

    /**
     * Marks the link as used: the password was replaced, the link no longer works.
     *
     * @throws \LogicException when the token is not usable
     */
    public function markUsed(): void
    {
        if (!$this->isUsable()) {
            throw new \LogicException('Only a usable password reset token can be used.');
        }

        $this->usedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
