<?php

namespace App\Controller\Api;

use App\Domain\Sprint\Exception\SprintNotClosedException;
use App\Domain\Sprint\Exception\SprintNotFoundException;
use App\Domain\Kanban\Exception\InvalidKanbanFilterException;
use App\Dto\TaskFilters;
use App\Dto\TeamView;
use App\Entity\Sprint;
use App\Repository\TeamRepository;
use App\Service\Comment\CommentViewFactory;
use App\Service\Sprint\ClosedSprintConsultation;
use App\Service\Sprint\ClosedSprintItem;
use App\Service\Sprint\FrozenOccurrenceValues;
use App\Service\Sprint\SprintOccurrenceViewFactory;
use App\Service\Task\TaskViewFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Consultation of the closed sprints (authenticated, read only; nothing reopens a sprint). Logic in
 * App\Service\Sprint\ClosedSprintConsultation.
 */
final class ClosedSprintController extends AbstractController
{
    public function __construct(
        private readonly ClosedSprintConsultation $consultation,
        private readonly TeamRepository $teams,
        private readonly TaskViewFactory $taskViews,
        private readonly CommentViewFactory $commentViews,
        private readonly SprintOccurrenceViewFactory $occurrenceViews,
        private readonly FrozenOccurrenceValues $frozenValues,
    ) {
    }

    /**
     * 200 {"team", "sprints": [{"id", "number", "name", "startedAt", "endedAt"}]}: every closed
     * sprint of the team, most recently closed first (archived teams included).
     * 404 {"error"}: unknown team.
     */
    #[Route('/api/teams/{id}/closed-sprints', name: 'api_team_closed_sprints', requirements: ['id' => Requirement::DIGITS], methods: ['GET'], format: 'json')]
    public function list(int $id): JsonResponse
    {
        $team = $this->teams->find($id);
        if (null === $team) {
            return $this->json(['error' => 'Team not found.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json([
            'team' => TeamView::fromTeam($team),
            'sprints' => array_map(fn (Sprint $sprint): array => [
                'id' => $sprint->getId(),
                'number' => $sprint->getNumber(),
                'name' => $sprint->getName(),
                'startedAt' => SprintOccurrenceViewFactory::formatDate($sprint->getStartedAt()),
                'endedAt' => SprintOccurrenceViewFactory::formatDate($sprint->getEndedAt()),
            ], $this->consultation->listForTeam($team)),
        ]);
    }

    /**
     * 200 {"id", "number", "name", "team", "startedAt", "endedAt", "types": [{"id", "name"}],
     * "items": [{"task", "atClosing", "archive", "occurrence", "closingComment"}]}, items in the order the
     * tasks entered the sprint (see App\Service\Sprint\ClosedSprintConsultation). "task" is the current
     * view of the task; "atClosing" {"title", "project": {"id", "name"}, "assignees": [developer summary]}
     * holds the title, project and assignees (in order) frozen at the closing (TASK 193; the current
     * ones of the task for an occurrence without frozen value). 404 {"error"}: unknown sprint.
     * 409 {"error"}: the sprint is still active. 422 {"error"}: invalid filter value.
     * Filters (repeated parameters project, type, assignee, team, status, see App\Dto\TaskFilters)
     * only restrict the items: project and assignee as frozen at the closing, type on the type at entry
     * (TASK 168), team on the current team of the task (TASK 157), status as recorded at the end of
     * the sprint. The order is unchanged. "types" lists the types at entry of every participation of
     * the sprint (not only the filtered items), each once, in the order of entry, deleted types included.
     */
    #[Route('/api/sprints/{id}', name: 'api_sprint_show', requirements: ['id' => Requirement::DIGITS], methods: ['GET'], format: 'json')]
    public function show(int $id, Request $request): JsonResponse
    {
        try {
            $filters = TaskFilters::fromQueryString((string) $request->server->get('QUERY_STRING'));
        } catch (InvalidKanbanFilterException $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $detail = $this->consultation->get($id, $filters);
        } catch (SprintNotFoundException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (SprintNotClosedException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        $sprint = $detail->sprint;
        $items = $detail->items;
        $tasks = array_map(static fn (ClosedSprintItem $item) => $item->occurrence->getTask(), $items);
        $taskViews = $this->taskViews->createMany($tasks);

        $comments = [];
        foreach ($items as $index => $item) {
            if (null !== $item->closingComment) {
                $comments[$index] = $item->closingComment;
            }
        }
        $commentViews = array_combine(array_keys($comments), $this->commentViews->createList(array_values($comments)));

        $developersById = $this->frozenValues->loadDevelopers(array_map(static fn (ClosedSprintItem $item) => $item->occurrence, $items));

        $result = [];
        foreach ($items as $index => $item) {
            $occurrence = $item->occurrence;
            $task = $occurrence->getTask();
            $result[] = [
                'task' => $taskViews[$index],
                'atClosing' => $this->occurrenceViews->atClosing($occurrence, $developersById),
                'archive' => $this->occurrenceViews->archive($task),
                'occurrence' => $this->occurrenceViews->occurrence($occurrence),
                'closingComment' => $commentViews[$index] ?? null,
            ];
        }

        return $this->json([
            'id' => $sprint->getId(),
            'number' => $sprint->getNumber(),
            'name' => $sprint->getName(),
            'team' => TeamView::fromTeam($sprint->getTeam()),
            'startedAt' => SprintOccurrenceViewFactory::formatDate($sprint->getStartedAt()),
            'endedAt' => SprintOccurrenceViewFactory::formatDate($sprint->getEndedAt()),
            'types' => $detail->types,
            'items' => $result,
        ]);
    }
}
