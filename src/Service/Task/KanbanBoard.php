<?php

namespace App\Service\Task;

use App\Entity\Sprint;
use App\Entity\Team;

/**
 * The team Kanban: its active sprint (null when the team has none) and the three fixed columns
 * (To do, In progress, Done), always in that order.
 *
 * @param list<KanbanColumn> $columns
 */
final readonly class KanbanBoard
{
    public function __construct(
        public Team $team,
        public ?Sprint $sprint,
        public array $columns,
    ) {
    }
}
