<?php

namespace App\Service\Sprint;

use App\Entity\Team;

/**
 * A team offered when starting a sprint: whether the developer belongs to it and whether it
 * already has an active sprint.
 */
final readonly class SprintTeamOption
{
    public function __construct(
        public Team $team,
        public bool $member,
        public bool $hasActiveSprint,
    ) {
    }
}
