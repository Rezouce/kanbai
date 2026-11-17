<?php

namespace App\Controller\Api;

use App\Domain\Sprint\Exception\InvalidSprintClosingTaskException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\NoActiveSprintException;
use App\Domain\Sprint\SprintClosingViolation;
use App\Dto\SprintClosingValidationRequest;
use App\Dto\TeamView;
use App\Entity\Sprint;
use App\Entity\SprintOccurrence;
use App\Repository\TeamRepository;
use App\Service\Sprint\SprintClosingPreparation;
use App\Service\Sprint\SprintClosingValidationItem;
use App\Service\Task\TaskViewFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Preparation of the sprint closing (authenticated, read only). Logic in
 * App\Service\Sprint\SprintClosingPreparation, rules in App\Domain\Sprint\SprintClosingRule.
 */
final class SprintClosingPreparationController extends AbstractController
{
    public function __construct(
        private readonly SprintClosingPreparation $preparation,
        private readonly EntityManagerInterface $entityManager,
        private readonly TeamRepository $teams,
        private readonly TaskViewFactory $views,
    ) {
    }

    /**
     * 200 {"team", "sprint": {"id", "number", "name"}, "items": [{"task", "plannedStoryPoints",
     * "initialTotalStoryPoints", "addedAfterStart"}]}. 404 {"error"}: unknown team. 409 {"error"}:
     * no active sprint.
     */
    #[Route('/api/teams/{id}/active-sprint/closing', name: 'api_team_sprint_closing', requirements: ['id' => Requirement::DIGITS], methods: ['GET'], format: 'json')]
    public function show(int $id): JsonResponse
    {
        $team = $this->teams->find($id);
        if (null === $team) {
            return $this->json(['error' => 'Team not found.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $result = $this->preparation->prepare($id);
        } catch (InvalidSprintTeamException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (NoActiveSprintException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => NoActiveSprintException::CODE], Response::HTTP_CONFLICT);
        }

        $taskViews = $this->views->createMany(array_map(static fn (SprintOccurrence $occurrence) => $occurrence->getTask(), $result->occurrences));

        return $this->json([
            'team' => TeamView::fromTeam($team),
            'sprint' => self::sprintJson($result->sprint),
            'items' => array_map(static fn (SprintOccurrence $occurrence, mixed $task): array => [
                'task' => $task,
                ...self::occurrenceJson($occurrence),
            ], $result->occurrences, $taskViews),
        ]);
    }

    /**
     * 200 {"items": [{"task", "plannedStoryPoints", "initialTotalStoryPoints", "addedAfterStart",
     * "doneStoryPoints", "remainingStoryPoints", "revisedTotalStoryPoints", "storyPointsModified", "comment"
     * (trimmed, null when blank), "violations"}],
     * "canClose"}: invalid entries are still 200 ("canClose": false). 404 {"error"}: unknown team.
     * 409 {"error"}: no active sprint. 422: malformed body, or {"error"}: a task not in the
     * active sprint.
     */
    #[Route('/api/teams/{id}/active-sprint/closing-validation', name: 'api_team_sprint_closing_validation', requirements: ['id' => Requirement::DIGITS], methods: ['POST'], format: 'json')]
    public function validate(int $id, #[MapRequestPayload] SprintClosingValidationRequest $payload): JsonResponse
    {
        if (null === $this->teams->find($id)) {
            return $this->json(['error' => 'Team not found.'], Response::HTTP_NOT_FOUND);
        }

        $entries = [];
        foreach ($payload->tasks as $entry) {
            $entries[(int) $entry->taskId] = ['done' => $entry->doneStoryPoints, 'remaining' => $entry->remainingStoryPoints, 'comment' => $entry->comment];
        }

        // Read only: the transaction only holds the locks and is always rolled back (unlike
        // wrapInTransaction(), a business error does not close the entity manager).
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $result = $this->preparation->validate($id, $entries);
        } catch (InvalidSprintTeamException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (InvalidSprintClosingTaskException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => InvalidSprintClosingTaskException::CODE], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (NoActiveSprintException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => NoActiveSprintException::CODE], Response::HTTP_CONFLICT);
        } finally {
            $connection->rollBack();
        }

        $taskViews = $this->views->createMany(array_map(static fn (SprintClosingValidationItem $item) => $item->occurrence->getTask(), $result->items));

        return $this->json([
            'items' => array_map(static fn (SprintClosingValidationItem $item, mixed $task): array => [
                'task' => $task,
                ...self::occurrenceJson($item->occurrence),
                'doneStoryPoints' => $item->doneStoryPoints,
                'remainingStoryPoints' => $item->remainingStoryPoints,
                'revisedTotalStoryPoints' => $item->revisedTotalStoryPoints,
                'storyPointsModified' => $item->storyPointsModified,
                'comment' => $item->comment,
                'violations' => array_map(static fn (SprintClosingViolation $violation): string => $violation->value, $item->violations),
            ], $result->items, $taskViews),
            'canClose' => $result->canClose(),
        ]);
    }

    /**
     * @return array{plannedStoryPoints: ?float, initialTotalStoryPoints: ?float, addedAfterStart: bool}
     */
    private static function occurrenceJson(SprintOccurrence $occurrence): array
    {
        return [
            'plannedStoryPoints' => $occurrence->getPlannedStoryPoints(),
            'initialTotalStoryPoints' => $occurrence->getInitialTotalStoryPoints(),
            'addedAfterStart' => $occurrence->isAddedAfterStart(),
        ];
    }

    /**
     * @return array{id: ?int, number: int, name: string}
     */
    private static function sprintJson(Sprint $sprint): array
    {
        return ['id' => $sprint->getId(), 'number' => $sprint->getNumber(), 'name' => $sprint->getName()];
    }
}
