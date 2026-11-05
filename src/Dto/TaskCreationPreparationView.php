<?php

namespace App\Dto;

/**
 * Everything needed to prepare a task creation: {"projects": [ProjectView], "teams": [TaskCreationTeamView]}.
 */
final readonly class TaskCreationPreparationView
{
    /**
     * @param list<ProjectView>          $projects
     * @param list<TaskCreationTeamView> $teams
     */
    public function __construct(
        public array $projects,
        public array $teams,
    ) {
    }
}
