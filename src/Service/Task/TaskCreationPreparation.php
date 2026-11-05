<?php

namespace App\Service\Task;

use App\Dto\ProjectView;
use App\Dto\TaskCreationPreparationView;
use App\Dto\TaskCreationTeamView;
use App\Dto\TaskTypeView;
use App\Entity\Developer;
use App\Entity\TeamTaskType;
use App\Repository\TeamRepository;
use App\Repository\TeamTaskTypeRepository;
use App\Service\Project\ProjectManagement;

/**
 * Catalogue needed to prepare a task creation, in one call: active projects (not filtered by
 * team), and the non-archived teams of the developer, each with its associated task types
 * (soft-deleted ones excluded). Projects, teams and types are ordered by name.
 */
final readonly class TaskCreationPreparation
{
    public function __construct(
        private ProjectManagement $projects,
        private TeamRepository $teams,
        private TeamTaskTypeRepository $teamTaskTypes,
    ) {
    }

    public function prepare(Developer $developer): TaskCreationPreparationView
    {
        $teams = [];
        foreach ($this->teams->findByMember($developer, includeArchived: false) as $team) {
            $teams[] = TaskCreationTeamView::fromTeam($team, array_map(
                static fn (TeamTaskType $association): TaskTypeView => TaskTypeView::fromTaskType($association->getTaskType()),
                $this->teamTaskTypes->findForTeam($team),
            ));
        }

        return new TaskCreationPreparationView(
            array_map(ProjectView::fromProject(...), $this->projects->list()),
            $teams,
        );
    }
}
