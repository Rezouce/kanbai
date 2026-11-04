<?php

namespace App\Controller\Api;

use App\Dto\TeamView;
use App\Repository\TeamRepository;
use App\Service\Sprint\SprintCapacityEntry;
use App\Service\Sprint\SprintCapacityHistory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Capacity history of a team (authenticated, read only, archived teams included). Logic in
 * App\Service\Sprint\SprintCapacityHistory.
 */
final class SprintCapacityHistoryController extends AbstractController
{
    private const string DATE_FORMAT = \DateTimeInterface::RFC3339_EXTENDED;

    public function __construct(
        private readonly SprintCapacityHistory $history,
        private readonly TeamRepository $teams,
    ) {
    }

    /**
     * 200 {"team", "sprints": [{"id", "number", "name", "startedAt", "endedAt", "doneStoryPoints",
     * "notPlannedStoryPoints"}], "averageDoneStoryPoints"}: the four last closed sprints at most,
     * most recently closed first (empty, average null, without closed sprint).
     * 404 {"error"}: unknown team.
     */
    #[Route('/api/teams/{id}/sprint-capacity-history', name: 'api_team_sprint_capacity_history', requirements: ['id' => Requirement::DIGITS], methods: ['GET'], format: 'json')]
    public function history(int $id): JsonResponse
    {
        $team = $this->teams->find($id);
        if (null === $team) {
            return $this->json(['error' => 'Team not found.'], Response::HTTP_NOT_FOUND);
        }

        $result = $this->history->forTeam($team);
        $utc = new \DateTimeZone('UTC');

        return $this->json([
            'team' => TeamView::fromTeam($team),
            'sprints' => array_map(static fn (SprintCapacityEntry $entry): array => [
                'id' => $entry->sprint->getId(),
                'number' => $entry->sprint->getNumber(),
                'name' => $entry->sprint->getName(),
                'startedAt' => $entry->sprint->getStartedAt()->setTimezone($utc)->format(self::DATE_FORMAT),
                'endedAt' => $entry->sprint->getEndedAt()?->setTimezone($utc)->format(self::DATE_FORMAT),
                'doneStoryPoints' => $entry->doneStoryPoints,
                'notPlannedStoryPoints' => $entry->notPlannedStoryPoints,
            ], $result->entries),
            'averageDoneStoryPoints' => $result->averageDoneStoryPoints(),
        ]);
    }
}
