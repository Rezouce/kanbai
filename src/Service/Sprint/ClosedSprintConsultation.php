<?php

namespace App\Service\Sprint;

use App\Domain\Sprint\Exception\SprintNotClosedException;
use App\Domain\Sprint\Exception\SprintNotFoundException;
use App\Entity\Sprint;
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
    public function get(int $sprintId): ClosedSprintDetail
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

        return new ClosedSprintDetail($sprint, array_map(
            static fn ($occurrence): ClosedSprintItem => new ClosedSprintItem(
                $occurrence,
                $commentsByOccurrence[(int) $occurrence->getId()] ?? null,
            ),
            $this->occurrences->findBySprint($sprint),
        ));
    }
}
