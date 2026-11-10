<?php

namespace App\Dto;

use App\Entity\Team;

/**
 * JSON representation of a team for the management screen:
 * {"id", "name", "archived", "actions": {"archive", "reactivate", "delete"}}.
 */
final readonly class TeamManagementView
{
    /**
     * @param array{archive: bool, reactivate: bool, delete: bool} $actions
     */
    public function __construct(
        public int $id,
        public string $name,
        public bool $archived,
        public array $actions,
    ) {
    }

    public static function fromTeam(Team $team, bool $hadSprint, bool $hasTasks): self
    {
        return new self((int) $team->getId(), $team->getName(), $team->isArchived(), [
            // Same rule as TeamManagement::archive(): an active team that has had a sprint or has tasks.
            'archive' => ($hadSprint || $hasTasks) && !$team->isArchived(),
            'reactivate' => $team->isArchived(),
            // Same rule as TeamManagement::delete(): no sprint ever, and no task (archived included).
            'delete' => !$hadSprint && !$hasTasks,
        ]);
    }
}
