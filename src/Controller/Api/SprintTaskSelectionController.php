<?php

namespace App\Controller\Api;

use App\Domain\Sprint\Exception\EmptySprintSelectionException;
use App\Domain\Sprint\Exception\InvalidSprintSelectionBoundException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\TeamHasActiveSprintException;
use App\Dto\SprintTaskSelectionRequest;
use App\Dto\TeamView;
use App\Repository\TeamRepository;
use App\Service\Sprint\SprintTaskSelection;
use App\Service\Task\TaskViewFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Selection of the tasks of a sprint to start (authenticated, read only). Logic in
 * App\Service\Sprint\SprintTaskSelection.
 */
final class SprintTaskSelectionController extends AbstractController
{
    public function __construct(
        private readonly SprintTaskSelection $selection,
        private readonly TeamRepository $teams,
        private readonly TaskViewFactory $views,
    ) {
    }

    /**
     * 200 {"team", "items"}: the selected tasks in backlog order (task JSON). 404 {"error"}:
     * unknown team. 422: malformed body (#[MapRequestPayload]), or {"error"}: archived team,
     * bound not in the backlog, nothing selected. 409 {"error"}: the team has an active sprint.
     */
    #[Route('/api/teams/{id}/sprint-selection', name: 'api_team_sprint_selection', requirements: ['id' => Requirement::DIGITS], methods: ['POST'], format: 'json')]
    public function select(int $id, #[MapRequestPayload] SprintTaskSelectionRequest $payload): JsonResponse
    {
        $team = $this->teams->find($id);
        if (null === $team) {
            return $this->json(['error' => 'Team not found.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $tasks = $this->selection->select($id, (int) $payload->boundTaskId);
        } catch (InvalidSprintTeamException|InvalidSprintSelectionBoundException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (EmptySprintSelectionException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => EmptySprintSelectionException::CODE], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (TeamHasActiveSprintException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => TeamHasActiveSprintException::CODE], Response::HTTP_CONFLICT);
        }

        return $this->json([
            'team' => TeamView::fromTeam($team),
            'items' => $this->views->createMany($tasks),
        ]);
    }
}
