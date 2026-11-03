<?php

namespace App\Controller\Api;

use App\Domain\Kanban\Exception\InvalidKanbanFilterException;
use App\Dto\KanbanQuery;
use App\Dto\TeamView;
use App\Service\Task\Kanban;
use App\Service\Team\TeamManagement;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Kanban of a team's active sprint (authenticated). Logic in App\Service\Task\Kanban; each item
 * is the task JSON of App\Service\Task\TaskViewFactory.
 */
final class TeamKanbanController extends AbstractController
{
    public function __construct(
        private readonly TeamManagement $teams,
        private readonly Kanban $kanban,
        private readonly SerializerInterface $serializer,
    ) {
    }

    /**
     * 200 {"team", "sprint", "columns"}; 404 {"error"} for an unknown team; 422 {"error"} for an
     * invalid filter value.
     */
    #[Route('/api/teams/{id}/kanban', name: 'api_team_kanban', requirements: ['id' => Requirement::DIGITS], methods: ['GET'], format: 'json')]
    public function show(int $id, Request $request): JsonResponse
    {
        $team = $this->teams->find($id);
        if (null === $team) {
            return $this->json(['error' => 'Team not found.'], 404);
        }

        try {
            $query = KanbanQuery::fromQueryString((string) $request->server->get('QUERY_STRING'));
        } catch (InvalidKanbanFilterException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        $board = $this->kanban->forTeam($team, $query);
        $sprint = $board->sprint;

        return $this->json([
            'team' => TeamView::fromTeam($team),
            'sprint' => null === $sprint ? null : [
                'id' => $sprint->getId(),
                'number' => $sprint->getNumber(),
                'name' => $sprint->getName(),
                'startedAt' => $sprint->getStartedAt()->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::RFC3339_EXTENDED),
            ],
            'columns' => array_map(
                fn ($column): array => [
                    'status' => $column->status->value,
                    'title' => $column->title,
                    'items' => array_map(
                        fn ($view): array => $this->serializer->normalize($view, 'json'),
                        $column->items,
                    ),
                ],
                $board->columns,
            ),
        ]);
    }
}
