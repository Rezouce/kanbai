<?php

namespace App\Entity;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Repository\DeveloperRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A developer account (human user of the SPA, owner of a personal MCP token).
 *
 * - The email is the login identifier: normalized (trimmed, lower-cased) at creation
 *   and immutable afterwards (no setter).
 * - The avatar is a reference (storage key/path), so replacing it is visible
 *   everywhere the developer is referenced, histories included.
 * - The MCP token is never stored in clear: see App\Service\Developer\McpTokenManager.
 * - Sessions: see isEqualTo(), which ends the open sessions of a developer whose password
 *   changed or who was deactivated.
 */
#[ORM\Entity(repositoryClass: DeveloperRepository::class)]
#[ORM\Table(name: 'developer')]
#[ORM\UniqueConstraint(name: 'uniq_developer_email', columns: ['email'])]
#[ORM\UniqueConstraint(name: 'uniq_developer_mcp_token_hash', columns: ['mcp_token_hash'])]
#[ORM\HasLifecycleCallbacks]
class Developer implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    #[Assert\NotBlank]
    #[Assert\Email]
    #[Assert\Length(max: 180)]
    private string $email;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: 255)]
    private string $name;

    /** Hashed password (never the clear one). */
    #[ORM\Column(length: 255)]
    private ?string $password = null;

    /** Reference (storage key/path) of the avatar file, null when none. */
    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $avatar = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $active = true;

    /** Incremented on deactivation and password change: a session holding another value is closed. */
    #[ORM\Column(options: ['default' => 0])]
    private int $sessionVersion = 0;

    /** Team selected in the SPA, kept across logins; null when none. Deleting the team clears it. */
    #[ORM\ManyToOne(targetEntity: Team::class)]
    #[ORM\JoinColumn(name: 'selected_team_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?Team $selectedTeam = null;

    /** SHA-256 (hex) of the MCP token, used to look the developer up from a token. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $mcpTokenHash = null;

    /** MCP token encrypted with a server-side key, so its owner can display it again. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $mcpTokenEncrypted = null;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $email, string $name)
    {
        $this->email = mb_strtolower(trim($email));
        $this->name = $name;
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    /**
     * @param string $hashedPassword already hashed with the UserPasswordHasher
     */
    public function setPassword(string $hashedPassword): void
    {
        if (null !== $this->password && $this->password !== $hashedPassword) {
            ++$this->sessionVersion;
        }
        $this->password = $hashedPassword;
    }

    public function getAvatar(): ?string
    {
        return $this->avatar;
    }

    public function setAvatar(?string $avatar): void
    {
        $this->avatar = $avatar;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function activate(): void
    {
        $this->active = true;
    }

    /**
     * Also bumps the session version: the sessions opened before are closed for good,
     * reactivating the account does not restore them.
     */
    public function deactivate(): void
    {
        if ($this->active) {
            ++$this->sessionVersion;
        }
        $this->active = false;
    }

    public function getSessionVersion(): int
    {
        return $this->sessionVersion;
    }

    public function getSelectedTeam(): ?Team
    {
        return $this->selectedTeam;
    }

    public function selectTeam(?Team $team): void
    {
        $this->selectedTeam = $team;
    }

    public function getMcpTokenHash(): ?string
    {
        return $this->mcpTokenHash;
    }

    public function getMcpTokenEncrypted(): ?string
    {
        return $this->mcpTokenEncrypted;
    }

    /**
     * Only App\Service\Developer\McpTokenManager should call this.
     */
    public function setMcpToken(string $tokenHash, string $encryptedToken): void
    {
        $this->mcpTokenHash = $tokenHash;
        $this->mcpTokenEncrypted = $encryptedToken;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Called by the firewall on every request of a session: $this is the developer stored
     * in the session, $user the one reloaded from the database. A difference ends the
     * session (401 on that request), so a deactivation or a password change (reset)
     * logs the developer out of every open session immediately. The session version
     * (incremented by both) makes it permanent: reactivating the account, or a password
     * hash that happens to match again, does not bring a session opened before back.
     * A session serialized without a version is refused.
     */
    public function isEqualTo(UserInterface $user): bool
    {
        if (!$user instanceof self) {
            return false;
        }

        return $this->id === $user->getId()
            && $this->getUserIdentifier() === $user->getUserIdentifier()
            && $this->samePassword($user->getPassword())
            && $this->active === $user->isActive()
            && $this->sessionVersion === $user->getSessionVersion()
            && $user->isActive();
    }

    /**
     * The session holds a crc32c of the hash (see __serialize()); a full hash (object not
     * coming from a session) is compared as is.
     */
    private function samePassword(?string $password): bool
    {
        if (null === $this->password || null === $password) {
            return $this->password === $password;
        }

        return $this->password === $password || hash_equals($this->password, hash('crc32c', $password));
    }

    /**
     * Only what the session needs is serialized (TASK 173): neither the password hash
     * (reduced to its crc32c), nor the MCP token, nor the selected team. The firewall
     * reloads the developer from the database on every request.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'password' => null === $this->password ? null : hash('crc32c', $this->password),
            'active' => $this->active,
            'sessionVersion' => $this->sessionVersion,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->id = $data['id'];
        $this->email = $data['email'];
        $this->password = $data['password'];
        $this->active = $data['active'];
        // A session from before the version existed gets -1, which never equals a stored version.
        $this->sessionVersion = $data['sessionVersion'] ?? -1;
    }

    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
