<?php

namespace App\Service\Task;

use App\Domain\Task\TaskStatus;
use App\Dto\TaskView;

/**
 * One fixed column of the team Kanban: its items are in backlog order.
 *
 * @param list<TaskView> $items
 */
final readonly class KanbanColumn
{
    public function __construct(
        public TaskStatus $status,
        public string $title,
        public array $items,
    ) {
    }
}
