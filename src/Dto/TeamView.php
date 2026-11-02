<?php

namespace App\Dto;

use App\Entity\Team;

/**
 * JSON representation of a team: {"id", "name", "archived"}.
 */
final readonly class TeamView
{
    public function __construct(
        public int $id,
        public string $name,
        public bool $archived,
    ) {
    }

    public static function fromTeam(Team $team): self
    {
        return new self((int) $team->getId(), $team->getName(), $team->isArchived());
    }
}
