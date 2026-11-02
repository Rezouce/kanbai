<?php

namespace App\Dto;

/**
 * Query string of GET /api/teams: ?includeArchived=1 also lists archived teams.
 */
final readonly class TeamListQuery
{
    public function __construct(
        public bool $includeArchived = false,
    ) {
    }
}
