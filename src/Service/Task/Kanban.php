<?php

namespace App\Service\Task;

use App\Domain\Task\TaskStatus;
use App\Dto\TaskFilters;
use App\Entity\Team;
use App\Repository\SprintRepository;
use App\Repository\TaskRepository;

/**
 * The Kanban of a team: the tasks of its active sprint (non-archived, Done included), in the
 * three fixed columns. Read only; the filters only restrict what is listed, never the order.
 */
final class Kanban
{
    private const array COLUMN_TITLES = [
        'todo' => 'To do',
        'in_progress' => 'In progress',
        'done' => 'Done',
    ];

    public function __construct(
        private readonly SprintRepository $sprints,
        private readonly TaskRepository $tasks,
        private readonly TaskViewFactory $views,
    ) {
    }

    public function forTeam(Team $team, TaskFilters $query): KanbanBoard
    {
        $sprint = $this->sprints->findActiveForTeam($team);
        $tasks = null === $sprint ? [] : $this->tasks->findKanbanTasks($sprint, $query);

        $views = [];
        foreach ($this->views->createMany($tasks) as $view) {
            $views[$view->status][] = $view;
        }

        $columns = [];
        foreach (TaskStatus::cases() as $status) {
            $columns[] = new KanbanColumn($status, self::COLUMN_TITLES[$status->value], $views[$status->value] ?? []);
        }

        return new KanbanBoard($team, $sprint, $columns);
    }
}
