<?php

namespace App\Entity;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Repository\InvitationRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * An invitation to create a developer account, sent by email by an existing developer.
 * Created only through App\Service\Invitation\InvitationSender.
 *
 * - The email is normalized (trimmed, lower-cased) like Developer's and immutable: the
 *   account created from the invitation uses it as is.
 * - The token is never stored in clear: only its SHA-256 (hex) hash, used for the lookup.
 * - Pending = neither consumed (account created, TASK 014) nor invalidated (replaced by a
 *   newer invitation to the same email). An invitation never expires.
 * - At most one pending invitation per email (partial unique index).
 * - A developer cannot be deleted while they sent invitations (developers are deactivated instead).
 */
#[ORM\Entity(repositoryClass: InvitationRepository::class)]
#[ORM\Table(name: 'invitation')]
#[ORM\UniqueConstraint(name: 'uniq_invitation_token_hash', columns: ['token_hash'])]
// The predicate is written as PostgreSQL returns it (pg_get_expr) so that the schema comparator sees no diff.
#[ORM\UniqueConstraint(name: 'uniq_invitation_pending_email', columns: ['email'], options: ['where' => '((consumed_at IS NULL) AND (invalidated_at IS NULL))'])]
class Invitation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $email;

    /** SHA-256 (hex) of the invitation token. */
    #[ORM\Column(length: 64)]
    private string $tokenHash;

    #[ORM\ManyToOne(targetEntity: Developer::class)]
    #[ORM\JoinColumn(name: 'invited_by_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Developer $invitedBy;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME, nullable: true)]
    private ?\DateTimeImmutable $consumedAt = null;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME, nullable: true)]
    private ?\DateTimeImmutable $invalidatedAt = null;

    public function __construct(string $email, string $tokenHash, Developer $invitedBy)
    {
        $this->email = self::normalizeEmail($email);
        $this->tokenHash = $tokenHash;
        $this->invitedBy = $invitedBy;
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * Same normalization as App\Entity\Developer (trim + lower-case).
     */
    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getInvitedBy(): Developer
    {
        return $this->invitedBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getConsumedAt(): ?\DateTimeImmutable
    {
        return $this->consumedAt;
    }

    public function getInvalidatedAt(): ?\DateTimeImmutable
    {
        return $this->invalidatedAt;
    }

    public function isPending(): bool
    {
        return null === $this->consumedAt && null === $this->invalidatedAt;
    }

    /**
     * Kills the link (a newer invitation replaces this one). No effect if no longer pending.
     */
    public function invalidate(): void
    {
        if ($this->isPending()) {
            $this->invalidatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        }
    }

    /**
     * Marks the invitation as used: an account was created from it, the link no longer works.
     *
     * @throws \LogicException when the invitation is no longer pending
     */
    public function consume(): void
    {
        if (!$this->isPending()) {
            throw new \LogicException('Only a pending invitation can be consumed.');
        }

        $this->consumedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
