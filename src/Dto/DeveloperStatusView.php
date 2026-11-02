<?php

namespace App\Dto;

use App\Entity\Developer;

/**
 * JSON representation of a developer with their account state
 * ({"id", "email", "name", "avatar", "active"}): developer lists and
 * deactivation/reactivation responses. Same guarantees as DeveloperView (no password
 * hash, no MCP token data, avatar as URL); build it with
 * App\Service\Developer\DeveloperViewFactory::createWithStatus().
 */
final readonly class DeveloperStatusView
{
    public function __construct(
        public int $id,
        public string $email,
        public string $name,
        public ?string $avatar,
        public bool $active,
    ) {
    }

    /**
     * @param string|null $avatarUrl URL of the avatar, null when the developer has none
     */
    public static function fromDeveloper(Developer $developer, ?string $avatarUrl): self
    {
        return new self(
            (int) $developer->getId(),
            $developer->getEmail(),
            $developer->getName(),
            $avatarUrl,
            $developer->isActive(),
        );
    }
}
