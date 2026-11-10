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

        $commentsByOccurrence = [];
        foreach ($this->comments->findBySprint($sprint) as $comment) {
            $occurrenceId = $comment->getSprintOccurrence()?->getId();
            if (null !== $occurrenceId) {
                $commentsByOccurrence[$occurrenceId] = $comment;
            }
        }

        $items = [];
        foreach ($this->occurrences->findBySprint($sprint) as $occurrence) {
            if ($this->matches($occurrence, $filters)) {
                $items[] = new ClosedSprintItem($occurrence, $commentsByOccurrence[(int) $occurrence->getId()] ?? null);
            }
        }

        return new ClosedSprintDetail($sprint, $items);
    }

    /**
     * Each filter ORs its values, the filters are ANDed. Project and type are read on the task,
     * the assignees are its current ones, the status is the one recorded at the end of the sprint.
     * The team is the one of the sprint, not the current team of the task: moving a task to another
     * team afterwards does not change the report of a closed sprint.
     */
    private function matches(SprintOccurrence $occurrence, TaskFilters $filters): bool
    {
        $task = $occurrence->getTask();

        if ([] !== $filters->projectIds && !\in_array($task->getProject()->getId(), $filters->projectIds, true)) {
            return false;
        }
        if ([] !== $filters->typeIds && !\in_array($task->getType()->getId(), $filters->typeIds, true)) {
            return false;
        }
        if ([] !== $filters->teamIds && !\in_array($occurrence->getSprint()->getTeam()->getId(), $filters->teamIds, true)) {
            return false;
        }
        if ([] !== $filters->statuses && !\in_array($occurrence->getStatusAtEnd(), $filters->statuses, true)) {
            return false;
        }
        if ([] !== $filters->assigneeIds) {
            $assigneeIds = array_map(static fn (Developer $developer): ?int => $developer->getId(), $task->getAssignees());
            if ([] === array_intersect($assigneeIds, $filters->assigneeIds)) {
                return false;
            }
        }

        return true;
    }
}
