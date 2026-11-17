<?php

namespace App\Controller\Api;

use App\Domain\Sprint\Exception\EmptySprintSelectionException;
use App\Domain\Sprint\Exception\InvalidSprintStartTaskException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\TeamHasActiveSprintException;
use App\Domain\Sprint\PlannedStoryPoints;
use App\Dto\SprintStartValidationRequest;
use App\Dto\TeamView;
use App\Repository\TeamRepository;
use App\Service\Sprint\SprintCapacityCheck;
use App\Service\Sprint\SprintStartValidation;
use App\Service\Sprint\SprintStartValidationItem;
use App\Service\Sprint\SprintStartValidationResult;
use App\Service\Task\TaskViewFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Validations before the sprint start (authenticated, read only). Logic in
 * App\Service\Sprint\SprintStartValidation, run in a transaction (locks, current state).
 */
final class SprintStartValidationController extends AbstractController
{
    public function __construct(
        private readonly SprintStartValidation $validation,
        private readonly SprintCapacityCheck $capacityCheck,
        private readonly EntityManagerInterface $entityManager,
        private readonly TeamRepository $teams,
        private readonly TaskViewFactory $views,
    ) {
    }

    /**
     * 200 {"team", "items": [{"task", "estimatedStoryPoints", "plannedStoryPoints",
     * "storyPointsRequired", "readyForWork", "missingStoryPoints", "violation",
     * "plannedViolation"}], "missingStoryPoints": {"warning", "taskIds", "confirmed"},
     * "excludedTaskIds" (missing_required_story_points: excluded from the start, not blocking),
     * "refusedTaskIds" (not_ready_for_work: they refuse it), "capacity": {"plannedStoryPoints", "averageDoneStoryPoints", "deviation",
     * "deviationPercent", "thresholdPercent", "warning"} (capacity check of the planned total of the kept tasks, null = 0,
     * informative: it never changes "canStart"), "canStart"}: a refused task and an unconfirmed warning are still 200
     * ("canStart": false). 404 {"error"}: unknown team. 422: malformed body, or {"error"}: archived
     * team, a task not in the backlog, no task. 409 {"error"}: the team has an active sprint.
     */
    #[Route('/api/teams/{id}/sprint-start-validation', name: 'api_team_sprint_start_validation', requirements: ['id' => Requirement::DIGITS], methods: ['POST'], format: 'json')]
    public function validate(int $id, #[MapRequestPayload] SprintStartValidationRequest $payload): JsonResponse
    {
        if (null === $this->teams->find($id)) {
            return $this->json(['error' => 'Team not found.'], Response::HTTP_NOT_FOUND);
        }

        $planned = [];
        foreach ($payload->tasks as $entry) {
            $planned[(int) $entry->taskId] = $entry->storyPoints;
        }

        try {
            /** @var SprintStartValidationResult $result */
            $result = $this->entityManager->wrapInTransaction(fn (): SprintStartValidationResult => $this->validation->validate($id, $planned, $payload->confirmMissingStoryPoints));
        } catch (InvalidSprintTeamException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (InvalidSprintStartTaskException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => InvalidSprintStartTaskException::CODE], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (EmptySprintSelectionException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => EmptySprintSelectionException::CODE], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (TeamHasActiveSprintException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => TeamHasActiveSprintException::CODE], Response::HTTP_CONFLICT);
        }

        $taskViews = $this->views->createMany(array_map(static fn (SprintStartValidationItem $item) => $item->task, $result->items));

        $total = PlannedStoryPoints::total(array_map(static fn (SprintStartValidationItem $item): ?float => $item->plannedStoryPoints, $result->keptItems()));
        $capacity = $this->capacityCheck->check($result->team, $total, false);

        return $this->json([
            'team' => TeamView::fromTeam($result->team),
            'items' => array_map(static fn (SprintStartValidationItem $item, mixed $task): array => [
                'task' => $task,
                'estimatedStoryPoints' => $item->estimatedStoryPoints,
                'plannedStoryPoints' => $item->plannedStoryPoints,
                'storyPointsRequired' => $item->storyPointsRequired,
                'readyForWork' => $item->readyForWork,
                'missingStoryPoints' => $item->missingStoryPoints,
                'violation' => $item->violation?->value,
                'plannedViolation' => $item->plannedViolation?->value,
            ], $result->items, $taskViews),
            'missingStoryPoints' => [
                'warning' => $result->missingStoryPointsWarning(),
                'taskIds' => $result->missingStoryPointsTaskIds(),
                'confirmed' => $result->confirmed,
            ],
            'excludedTaskIds' => $result->excludedTaskIds(),
            'refusedTaskIds' => $result->refusedTaskIds(),
            'capacity' => [
                'plannedStoryPoints' => $total,
                'averageDoneStoryPoints' => $capacity->averageDoneStoryPoints,
                'deviation' => $capacity->deviation,
                'deviationPercent' => $capacity->deviationPercent(),
                'thresholdPercent' => $capacity->thresholdPercent(),
                'warning' => $capacity->warning,
            ],
            'canStart' => $result->canStart(),
        ]);
    }
}
