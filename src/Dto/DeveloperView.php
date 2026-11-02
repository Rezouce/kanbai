<?php

namespace App\Dto;

use App\Entity\Developer;

/**
 * Public JSON representation of a developer ({"id", "email", "name", "avatar"}).
 *
 * The only shape in which a developer leaves the API: it never carries the
 * password hash nor any MCP token data. "avatar" is the URL of the avatar
 * (GET /api/developers/{id}/avatar), never the storage reference; build views with
 * App\Service\Developer\DeveloperViewFactory, which generates that URL.
 */
final readonly class DeveloperView
{
    public function __construct(
        public int $id,
        public string $email,
        public string $name,
        public ?string $avatar,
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
        );
    }
}
