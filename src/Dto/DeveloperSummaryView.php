<?php

namespace App\Dto;

use App\Entity\Developer;

/**
 * Compact JSON representation of a developer embedded in other views (task creator,
 * assignees...): {"id", "name", "avatar"}. Like DeveloperView, never any secret; "avatar" is
 * the avatar URL, built by App\Service\Developer\DeveloperViewFactory::createSummary().
 */
final readonly class DeveloperSummaryView
{
    public function __construct(
        public int $id,
        public string $name,
        public ?string $avatar,
    ) {
    }

    /**
     * @param string|null $avatarUrl URL of the avatar, null when the developer has none
     */
    public static function fromDeveloper(Developer $developer, ?string $avatarUrl): self
    {
        return new self((int) $developer->getId(), $developer->getName(), $avatarUrl);
    }
}
