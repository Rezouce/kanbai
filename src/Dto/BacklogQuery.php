<?php

namespace App\Dto;

/**
 * Query string of GET /api/teams/{id}/backlog: ?includeDone=1 lists the Done tasks,
 * ?includeInActiveSprint=1 the tasks of an active sprint.
 */
final readonly class BacklogQuery
{
    public function __construct(
        public bool $includeDone = false,
        public bool $includeInActiveSprint = false,
    ) {
    }
}
