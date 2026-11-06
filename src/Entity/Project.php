<?php

namespace App\Entity;

use App\Doctrine\Type\UtcDateTimeImmutableMicroType;
use App\Repository\ProjectRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A project tasks are attached to.
 *
 * - Projects are global: they are independent of teams, any team can work on any project.
 * - The URL is optional: it is trimmed and an empty value means "no URL" (null).
 * - Projects are never deleted while referenced by tasks: they are archived instead.
 * - Names are unique case-insensitively (archived projects included): checked by
 *   App\Service\Project\ProjectManagement and enforced by the unique index
 *   uniq_project_name_lower on LOWER(name), created by a migration only (an expression
 *   index cannot be mapped), see docs/architecture.md.
 */
#[ORM\Entity(repositoryClass: ProjectRepository::class)]
#[ORM\Table(name: 'project')]
#[ORM\HasLifecycleCallbacks]
class Project
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: 255)]
    private string $name;

    #[ORM\Column(length: 2048, nullable: true)]
    #[Assert\Url(protocols: ['http', 'https'], requireTld: false)]
    #[Assert\Length(max: 2048)]
    private ?string $url = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $archived = false;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: UtcDateTimeImmutableMicroType::NAME)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $name, ?string $url = null)
    {
        $this->name = $name;
        $this->url = self::normalizeUrl($url);
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function rename(string $name): void
    {
        $this->name = $name;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function setUrl(?string $url): void
    {
        $this->url = self::normalizeUrl($url);
    }

    public function isArchived(): bool
    {
        return $this->archived;
    }

    public function archive(): void
    {
        $this->archived = true;
    }

    public function reactivate(): void
    {
        $this->archived = false;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private static function normalizeUrl(?string $url): ?string
    {
        $url = null === $url ? null : trim($url);

        return '' === $url ? null : $url;
    }
}
