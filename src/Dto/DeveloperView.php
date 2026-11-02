<?php

namespace App\Dto;

use App\Entity\Developer;

/**
 * Public JSON representation of a developer ({"id", "email", "name", "avatar"}).
 *
 * The only shape in which a developer leaves the API: it never carries the
 * password hash nor any MCP token data.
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

    public static function fromDeveloper(Developer $developer): self
    {
        return new self(
            (int) $developer->getId(),
            $developer->getEmail(),
            $developer->getName(),
            $developer->getAvatar(),
        );
    }
}