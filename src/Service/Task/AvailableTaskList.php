<?php

namespace App\Service\Task;

use App\Dto\TaskView;
use App\Entity\Developer;
use App\Repository\TaskRepository;
use App\Repository\TeamRepository;

/**
 * Tasks an agent can pick up: To do, unassigned, not blocked, not archived, planned in the active
 * sprint of a non-archived team of the developer. Team-scoped (teammates get the same list), in
 * backlog order. Read-only.
 */
final readonly class AvailableTaskList
{
    public function __construct(
        private TeamRepository $teams,
        private TaskRepository $tasks,
        private TaskViewFactory $views,
    ) {
    }

    /**
     * @return list<TaskView>
     */
    public function listFor(Developer $developer): array
    {
        $teams = $this->teams->findByMember($developer, includeArchived: false);

        return $this->views->createMany($this->tasks->findAvailableInActiveSprints($teams));
    }
}
