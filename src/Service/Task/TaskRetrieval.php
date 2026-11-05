<?php

namespace App\Service\Task;

use App\Dto\ProjectView;
use App\Entity\Developer;
use App\Repository\TaskRepository;

/**
 * Retrieval of one task by its ID for the MCP: the task detail JSON of TaskDetailViewFactory, with
 * the full project information (ProjectView) in place of the {"id", "name"} of the API.
 * Not limited to the teams of the developer; an unknown or archived task is not returned.
 */
final readonly class TaskRetrieval
{
    public function __construct(
        private TaskRepository $tasks,
        private TaskDetailViewFactory $detailViews,
    ) {
    }

    /**
     * @return array<string, mixed>|null null when the task does not exist or is archived
     */
    public function retrieve(int $id, Developer $developer): ?array
    {
        $task = $this->tasks->find($id);
        if (null === $task || $task->isArchived()) {
            return null;
        }

        return [
            ...$this->detailViews->create($task, $developer),
            'project' => ProjectView::fromProject($task->getProject()),
        ];
    }
}
