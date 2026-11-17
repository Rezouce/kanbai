<?php

namespace App\Controller\Api;

use App\Domain\Kanban\Exception\InvalidKanbanFilterException;
use App\Dto\BacklogQuery;
use App\Dto\TaskFilters;
use App\Dto\TeamView;
use App\Entity\Task;
use App\Service\Task\Backlog;
use App\Service\Task\BacklogEntry;
use App\Service\Task\BacklogOptions;
use App\Service\Task\TaskViewFactory;
use App\Service\Team\TeamManagement;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Backlog of a team (authenticated). Logic in App\Service\Task\Backlog; each item is the task
 * JSON of App\Service\Task\TaskViewFactory plus "inActiveSprint".
 */
final class TeamBacklogController extends AbstractController
{
    public function __construct(
        private readonly TeamManagement $teams,
        private readonly Backlog $backlog,
        private readonly TaskViewFactory $views,
        private readonly SerializerInterface $serializer,
    ) {
    }

    /**
     * 200 {"team", "items"}; 404 {"error"} for an unknown team (archived teams included);
     * 422 {"error"} for an invalid filter value. The filters (repeated parameters project, type,
     * assignee, team, status, see App\Dto\TaskFilters) only restrict the list.
     */
    #[Route('/api/teams/{id}/backlog', name: 'api_team_backlog', requirements: ['id' => Requirement::DIGITS], methods: ['GET'], format: 'json')]
    public function show(int $id, Request $request, #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)] BacklogQuery $query = new BacklogQuery()): JsonResponse
    {
        $team = $this->teams->find($id);
        if (null === $team) {
            return $this->json(['error' => 'Team not found.'], 404);
        }

        try {
            $filters = TaskFilters::fromQueryString((string) $request->server->get('QUERY_STRING'));
        } catch (InvalidKanbanFilterException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        $entries = $this->backlog->forTeam($team, new BacklogOptions($query->includeDone, $query->includeInActiveSprint), $filters);

        $views = $this->views->createMany(array_map(static fn (BacklogEntry $entry): Task => $entry->task, $entries));
        $items = [];
        foreach ($entries as $index => $entry) {
            $items[] = $this->serializer->normalize($views[$index], 'json') + ['inActiveSprint' => $entry->inActiveSprint];
        }

        return $this->json([
            'team' => TeamView::fromTeam($team),
            'items' => $items,
        ]);
    }
}
