<?php

namespace App\Service\Sprint;

use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\TeamHasActiveSprintException;
use App\Entity\Developer;
use App\Entity\Team;
use App\Repository\SprintRepository;
use App\Repository\TeamRepository;

/**
 * Choice of the team of a sprint to start.
 *
 * - Every active team is offered, the developer's teams first: membership is informative and
 *   never restricts the choice. Nothing is pre-selected.
 * - select() is the server-side check of the chosen team (unknown, archived, already has an
 *   active sprint). It does not lock: starting the sprint must lock the team row and rely on
 *   the partial unique index (one active sprint per team) for concurrent starts.
 */
final readonly class SprintTeamSelection
{
    public function __construct(
        private TeamRepository $teams,
        private SprintRepository $sprints,
    ) {
    }

    /**
     * Active teams (archived ones too with $includeArchived), the developer's ones first, then the others; each group by name then id.
     *
     * @return list<SprintTeamOption>
     */
    public function options(Developer $developer, bool $includeArchived = false): array
    {
        $memberIds = array_map(static fn (Team $team): ?int => $team->getId(), $this->teams->findByMember($developer));
        $busyIds = $this->sprints->findTeamIdsWithActiveSprint();

        $mine = [];
        $others = [];
        foreach ($this->teams->findAllOrderedByName($includeArchived) as $team) {
            $member = \in_array($team->getId(), $memberIds, true);
            $option = new SprintTeamOption($team, $member, \in_array($team->getId(), $busyIds, true));
            if ($member) {
                $mine[] = $option;
            } else {
                $others[] = $option;
            }
        }

        return [...$mine, ...$others];
    }

    /**
     * @throws InvalidSprintTeamException   unknown or archived team
     * @throws TeamHasActiveSprintException the team already has an active sprint
     */
    public function select(int $teamId): Team
    {
        $team = $this->teams->find($teamId);
        if (null === $team) {
            throw InvalidSprintTeamException::notFound($teamId);
        }
        if ($team->isArchived()) {
            throw InvalidSprintTeamException::archived($team->getName());
        }
        if (null !== $this->sprints->findActiveForTeam($team)) {
            throw TeamHasActiveSprintException::forTeam($team->getName());
        }

        return $team;
    }
}
