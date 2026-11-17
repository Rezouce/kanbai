<?php

namespace App\Controller\Api;

use App\Domain\Sprint\Exception\InvalidSprintStartTaskException;
use App\Domain\Sprint\Exception\InvalidSprintTeamException;
use App\Domain\Sprint\Exception\NoActiveSprintException;
use App\Domain\Sprint\Exception\SprintTaskAdditionRefusedException;
use App\Dto\SprintTaskAdditionRequest;
use App\Repository\TeamRepository;
use App\Service\Sprint\SprintTaskAddition;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Adding a task to the active sprint of a team (authenticated). Logic in
 * App\Service\Sprint\SprintTaskAddition.
 */
final class SprintTaskAdditionController extends AbstractController
{
    public function __construct(
        private readonly SprintTaskAddition $addition,
        private readonly TeamRepository $teams,
    ) {
    }

    /**
     * Body {"taskId"}. 201 {"sprintId", "taskId", "addedAfterStart", "expectedStatus", "status"}.
     * 404 {"error"}: unknown team. 409 {"error"}: no active sprint. 422: malformed body, or
     * {"error"}: archived team, task not in the backlog, or {"error", "violation"}: refused.
     */
    #[Route('/api/teams/{id}/active-sprint/tasks', name: 'api_team_active_sprint_task_add', requirements: ['id' => Requirement::DIGITS], methods: ['POST'], format: 'json')]
    public function add(int $id, #[MapRequestPayload] SprintTaskAdditionRequest $payload): JsonResponse
    {
        if (null === $this->teams->find($id)) {
            return $this->json(['error' => 'Team not found.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $occurrence = $this->addition->add($id, (int) $payload->taskId);
        } catch (SprintTaskAdditionRefusedException $e) {
            return $this->json(['error' => $e->getMessage(), 'violation' => $e->violation->value], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (InvalidSprintTeamException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (InvalidSprintStartTaskException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => InvalidSprintStartTaskException::CODE], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (NoActiveSprintException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => NoActiveSprintException::CODE], Response::HTTP_CONFLICT);
        }

        return $this->json([
            'sprintId' => $occurrence->getSprint()->getId(),
            'taskId' => $occurrence->getTask()->getId(),
            'addedAfterStart' => $occurrence->isAddedAfterStart(),
            'expectedStatus' => $occurrence->getExpectedStatus()->value,
            'status' => $occurrence->getTask()->getStatus()->value,
        ], Response::HTTP_CREATED);
    }
}
