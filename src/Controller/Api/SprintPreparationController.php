<?php

namespace App\Controller\Api;

use App\Domain\Sprint\Exception\EmptySprintSelectionException;
use App\Domain\Sprint\Exception\InvalidSprintSelectionBoundException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\TeamHasActiveSprintException;
use App\Dto\SprintPreparationRequest;
use App\Dto\TeamView;
use App\Repository\TeamRepository;
use App\Service\Sprint\SprintPreparation;
use App\Service\Sprint\SprintPreparationItem;
use App\Service\Task\TaskViewFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Preparation step of a sprint to start (authenticated, read only). Logic in
 * App\Service\Sprint\SprintPreparation.
 */
final class SprintPreparationController extends AbstractController
{
    public function __construct(
        private readonly SprintPreparation $preparation,
        private readonly TeamRepository $teams,
        private readonly TaskViewFactory $views,
    ) {
    }

    /**
     * 200 {"team", "items": [{"task", "estimatedStoryPoints", "plannedStoryPoints",
     * "storyPointsRequired", "violation"}], "totalPlannedStoryPoints", "valid", "capacity":
     * {"averageDoneStoryPoints", "deviation", "deviationPercent", "thresholdPercent", "warning",
     * "confirmed"}, "canContinue"}: invalid planned
     * values are still 200 (violation per item, "valid": false), as is an unconfirmed capacity
     * warning ("canContinue": false). 404 {"error"}: unknown team.
     * 422: malformed body (#[MapRequestPayload]), or {"error"}: archived team, bound not in the
     * backlog, nothing selected. 409 {"error"}: the team has an active sprint.
     */
    #[Route('/api/teams/{id}/sprint-preparation', name: 'api_team_sprint_preparation', requirements: ['id' => Requirement::DIGITS], methods: ['POST'], format: 'json')]
    public function prepare(int $id, #[MapRequestPayload] SprintPreparationRequest $payload): JsonResponse
    {
        $team = $this->teams->find($id);
        if (null === $team) {
            return $this->json(['error' => 'Team not found.'], Response::HTTP_NOT_FOUND);
        }

        $planned = [];
        foreach ($payload->planned as $entry) {
            $planned[(int) $entry->taskId] = $entry->storyPoints;
        }

        try {
            $result = $this->preparation->prepare($id, (int) $payload->boundTaskId, $planned, $payload->confirmCapacityWarning);
        } catch (InvalidSprintTeamException|InvalidSprintSelectionBoundException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (EmptySprintSelectionException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => EmptySprintSelectionException::CODE], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (TeamHasActiveSprintException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => TeamHasActiveSprintException::CODE], Response::HTTP_CONFLICT);
        }

        $taskViews = $this->views->createMany(array_map(static fn (SprintPreparationItem $item) => $item->task, $result->items));

        return $this->json([
            'team' => TeamView::fromTeam($team),
            'items' => array_map(static fn (SprintPreparationItem $item, mixed $task): array => [
                'task' => $task,
                'estimatedStoryPoints' => $item->estimatedStoryPoints,
                'plannedStoryPoints' => $item->plannedStoryPoints,
                'storyPointsRequired' => $item->storyPointsRequired,
                'violation' => $item->violation?->value,
            ], $result->items, $taskViews),
            'totalPlannedStoryPoints' => $result->totalPlannedStoryPoints,
            'valid' => $result->isValid(),
            'capacity' => [
                'averageDoneStoryPoints' => $result->capacity->averageDoneStoryPoints,
                'deviation' => $result->capacity->deviation,
                'deviationPercent' => $result->capacity->deviationPercent(),
                'thresholdPercent' => $result->capacity->thresholdPercent(),
                'warning' => $result->capacity->warning,
                'confirmed' => $result->capacity->confirmed,
            ],
            'canContinue' => $result->canContinue(),
        ]);
    }
}
