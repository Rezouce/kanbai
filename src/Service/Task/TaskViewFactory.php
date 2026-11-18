<?php

namespace App\Service\Task;

use App\Dto\ReferenceView;
use App\Dto\TaskView;
use App\Entity\Task;
use App\Repository\TeamTaskTypeRepository;
use App\Service\Developer\DeveloperViewFactory;

/**
 * Builds the task JSON (App\Dto\TaskView): the single place shaping a task for the API
 * (detail now; backlog, Kanban and MCP later should reuse it, or a batch variant of it).
 *
 * "readyForWork" comes from ReadyForWork (never re-implemented here); "requiredApprovals" is
 * the rule of the association of the task type with the task team, null when not associated.
 * Dates are ISO 8601 in UTC with milliseconds. Costs two association lookups per task
 * (ReadyForWork + rules): for lists, add a batch variant fed with
 * TeamTaskTypeRepository::findForTeam() (see ReadyForWork, TASK 037).
 */
final class TaskViewFactory
{
    private const string DATE_FORMAT = \DateTimeInterface::RFC3339_EXTENDED;

    public function __construct(
        private readonly ReadyForWork $readyForWork,
        private readonly TeamTaskTypeRepository $associations,
        private readonly DeveloperViewFactory $developerViews,
    ) {
    }

    public function create(Task $task): TaskView
    {
        $association = $this->associations->findOneByTeamAndType($task->getTeam(), $task->getType());

        return $this->build($task, $this->readyForWork->isReady($task), $association?->getRequiredApprovals());
    }

    /**
     * Same JSON as create() for each task, in the same order, with a bounded number of queries
     * (ReadyForWork::evaluateMany() and one query for the rules of all the teams).
     *
     * @param list<Task> $tasks
     *
     * @return list<TaskView>
     */
    public function createMany(array $tasks): array
    {
        if ([] === $tasks) {
            return [];
        }

        $ready = $this->readyForWork->evaluateMany($tasks);

        $teams = [];
        foreach ($tasks as $task) {
            $teams[$task->getTeam()->getId()] = $task->getTeam();
        }
        $rules = [];
        foreach ($this->associations->findForTeams(array_values($teams)) as $association) {
            $rules[$association->getTeam()->getId().':'.$association->getTaskType()->getId()] = $association->getRequiredApprovals();
        }

        $views = [];
        foreach ($tasks as $task) {
            $key = $task->getTeam()->getId().':'.$task->getType()->getId();
            $views[] = $this->build($task, $ready[$task->getId()], $rules[$key] ?? null);
        }

        return $views;
    }

    private function build(Task $task, bool $readyForWork, ?int $requiredApprovals): TaskView
    {
        $project = $task->getProject();
        $team = $task->getTeam();
        $type = $task->getType();

        return new TaskView(
            id: (int) $task->getId(),
            title: $task->getTitle(),
            description: $task->getDescription(),
            dod: $task->getDod(),
            project: new ReferenceView((int) $project->getId(), $project->getName()),
            team: new ReferenceView((int) $team->getId(), $team->getName()),
            type: new ReferenceView((int) $type->getId(), $type->getName()),
            storyPoints: $task->getStoryPoints(),
            status: $task->getStatus()->value,
            backlogPosition: $task->getBacklogPosition(),
            blocked: $task->isBlocked(),
            readyForWork: $readyForWork,
            approvalCount: $this->readyForWork->countApprovals($task),
            requiredApprovals: $requiredApprovals,
            creator: $this->developerViews->createSummary($task->getCreator()),
            assignees: array_values(array_map($this->developerViews->createSummary(...), $task->getAssignees())),
            version: $task->getVersion(),
            createdAt: self::formatDate($task->getCreatedAt()),
            updatedAt: self::formatDate($task->getUpdatedAt()),
        );
    }

    private static function formatDate(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format(self::DATE_FORMAT);
    }
}
