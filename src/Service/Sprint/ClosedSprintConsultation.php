<?php

namespace App\Service\Sprint;

use App\Domain\Sprint\Exception\SprintNotClosedException;
use App\Domain\Sprint\Exception\SprintNotFoundException;
use App\Dto\TaskFilters;
use App\Entity\Developer;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Entity\Team;
use App\Repository\CommentRepository;
use App\Repository\SprintOccurrenceRepository;
use App\Repository\SprintRepository;

/**
 * Consultation of the closed sprints (read only, nothing is written): the list of the closed
 * sprints of a team and the detail of one closed sprint with its tasks and closing comments.
 */
final readonly class ClosedSprintConsultation
{
    public function __construct(
        private SprintRepository $sprints,
        private SprintOccurrenceRepository $occurrences,
        private CommentRepository $comments,
    ) {
    }

    /**
     * Every closed sprint of the team, most recently closed first.
     *
     * @return list<Sprint>
     */
    public function listForTeam(Team $team): array
    {
        return $this->sprints->findClosedForTeam($team);
    }

    /**
     * @throws SprintNotFoundException unknown sprint
     * @throws SprintNotClosedException the sprint is still active
     */
    public function get(int $sprintId, TaskFilters $filters = new TaskFilters()): ClosedSprintDetail
    {
        $sprint = $this->sprints->find($sprintId);
        if (null === $sprint) {
            throw SprintNotFoundException::withId($sprintId);
        }
        if (null === $sprint->getEndedAt()) {
            throw SprintNotClosedException::withId($sprintId);
        }

        return $this->detail($sprint, $filters);
    }

    /**
     * Same as get(), but the sprint may also be active (TASK 156, meeting report): its filters then
     * apply to the current values of the tasks.
     *
     * @throws SprintNotFoundException unknown sprint
     */
    public function getClosedOrActive(int $sprintId, TaskFilters $filters = new TaskFilters()): ClosedSprintDetail
    {
        $sprint = $this->sprints->find($sprintId);
        if (null === $sprint) {
            throw SprintNotFoundException::withId($sprintId);
        }

        return $this->detail($sprint, $filters);
    }

    private function detail(Sprint $sprint, TaskFilters $filters): ClosedSprintDetail
    {
        $commentsByOccurrence = [];
        foreach ($this->comments->findBySprint($sprint) as $comment) {
            $occurrenceId = $comment->getSprintOccurrence()?->getId();
            if (null !== $occurrenceId) {
                $commentsByOccurrence[$occurrenceId] = $comment;
            }
        }

        $items = [];
        $types = [];
        foreach ($this->occurrences->findBySprint($sprint) as $occurrence) {
            $typeAtEntry = $occurrence->getTypeAtEntry();
            $types[(int) $typeAtEntry->getId()] ??= ['id' => $typeAtEntry->getId(), 'name' => $typeAtEntry->getName()];
            if ($this->matches($occurrence, $filters)) {
                $items[] = new ClosedSprintItem($occurrence, $commentsByOccurrence[(int) $occurrence->getId()] ?? null);
            }
        }

        return new ClosedSprintDetail($sprint, $items, array_values($types));
    }

    /**
     * Each filter ORs its values, the filters are ANDed. For a closed sprint, the project and the
     * assignees are the ones frozen at the closing (TASK 156; the current ones of the task for an
     * occurrence without frozen value), the status is the one
     * recorded at the end of the sprint. For an active sprint, project, assignees and status are the
     * current ones of the task. In both cases the type is the type at entry (TASK 168), the one shown
     * in the row. The team is the current team of the task, not the one of the sprint
     * (TASK 157): a task moved to another team after the sprint is found under its new team.
     */
    private function matches(SprintOccurrence $occurrence, TaskFilters $filters): bool
    {
        $task = $occurrence->getTask();
        $closed = null !== $occurrence->getSprint()->getEndedAt();

        if ([] !== $filters->projectIds) {
            $project = $closed ? ($occurrence->getProjectAtClosing() ?? $task->getProject()) : $task->getProject();
            if (!\in_array($project->getId(), $filters->projectIds, true)) {
                return false;
            }
        }
        if ([] !== $filters->typeIds && !\in_array($occurrence->getTypeAtEntry()->getId(), $filters->typeIds, true)) {
            return false;
        }
        if ([] !== $filters->teamIds && !\in_array($task->getTeam()->getId(), $filters->teamIds, true)) {
            return false;
        }
        if ([] !== $filters->statuses) {
            $status = $closed ? $occurrence->getStatusAtEnd() : $task->getStatus();
            if (!\in_array($status, $filters->statuses, true)) {
                return false;
            }
        }
        if ([] !== $filters->assigneeIds) {
            $assigneeIds = ($closed ? $occurrence->getAssigneeIdsAtClosing() : null)
                ?? array_map(static fn (Developer $developer): ?int => $developer->getId(), $task->getAssignees());
            if ([] === array_intersect($assigneeIds, $filters->assigneeIds)) {
                return false;
            }
        }

        return true;
    }
}
