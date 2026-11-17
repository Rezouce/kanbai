<?php

namespace App\Controller\Api;

use App\Domain\ConfirmationRequiredException;
use App\Domain\Team\Exception\TeamHasSprintsException;
use App\Domain\Team\Exception\TeamHasTasksException;
use App\Domain\Team\Exception\TeamNeverHadSprintException;
use App\Dto\TeamDeletionRequest;
use App\Dto\TeamListQuery;
use App\Dto\TeamRequest;
use App\Dto\TeamManagementView;
use App\Dto\TeamView;
use App\Entity\Team;
use App\Service\Team\TeamManagement;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Teams (authenticated, see access_control in security.yaml). Any developer may manage
 * any team: membership is not required. Logic in App\Service\Team\TeamManagement.
 */
#[Route('/api/teams', format: 'json')]
final class TeamController extends AbstractController
{
    private const string NOT_FOUND = 'Team not found.';

    public function __construct(private readonly TeamManagement $teams)
    {
    }

    #[Route('', name: 'api_team_list', methods: ['GET'])]
    public function list(#[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)] TeamListQuery $query = new TeamListQuery()): JsonResponse
    {
        return $this->json(array_map(TeamView::fromTeam(...), $this->teams->list($query->includeArchived)));
    }

    /**
     * Every team (active and archived) with the actions the screen may offer.
     */
    #[Route('/management', name: 'api_team_management', methods: ['GET'])]
    public function management(): JsonResponse
    {
        return $this->json(array_map(
            fn (Team $team): TeamManagementView => TeamManagementView::fromTeam($team, $this->teams->hasHadSprint($team), $this->teams->hasTasks($team)),
            $this->teams->list(true),
        ));
    }

    #[Route('/{id}', name: 'api_team_show', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function show(int $id): JsonResponse
    {
        $team = $this->teams->find($id);
        if (null === $team) {
            return $this->notFound();
        }

        return $this->json(TeamView::fromTeam($team));
    }

    #[Route('', name: 'api_team_create', methods: ['POST'])]
    public function create(#[MapRequestPayload] TeamRequest $request): JsonResponse
    {
        try {
            $team = $this->teams->create($request->name);
        } catch (ValidationFailedException $e) {
            return $this->json($e->getViolations(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(TeamView::fromTeam($team), Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'api_team_rename', requirements: ['id' => Requirement::DIGITS], methods: ['PATCH'])]
    public function rename(int $id, #[MapRequestPayload] TeamRequest $request): JsonResponse
    {
        $team = $this->teams->find($id);
        if (null === $team) {
            return $this->notFound();
        }

        try {
            $this->teams->rename($team, $request->name);
        } catch (ValidationFailedException $e) {
            return $this->json($e->getViolations(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(TeamView::fromTeam($team));
    }

    /**
     * 204 when the team never had a sprint and has no task; 409 {"error"} otherwise. Body
     * {"confirmed": true} (App\Dto\TeamDeletionRequest): 422 {"error"} without the boolean
     * "confirmed": true (checked after the 409 refusals, before any write). Archiving is
     * reversible and does not need it.
     */
    #[Route('/{id}', name: 'api_team_delete', requirements: ['id' => Requirement::DIGITS], methods: ['DELETE'])]
    public function delete(int $id, #[MapRequestPayload] ?TeamDeletionRequest $payload = null): Response
    {
        $team = $this->teams->find($id);
        if (null === $team) {
            return $this->notFound();
        }

        try {
            $this->teams->delete($team, true === $payload?->confirmed);
        } catch (TeamHasSprintsException|TeamHasTasksException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        } catch (ConfirmationRequiredException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /**
     * Logical archiving (idempotent); 409 {"error"} when the team has neither a sprint nor a task (TASK 127).
     */
    #[Route('/{id}/archive', name: 'api_team_archive', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function archive(int $id): JsonResponse
    {
        $team = $this->teams->find($id);
        if (null === $team) {
            return $this->notFound();
        }

        try {
            $this->teams->archive($team);
        } catch (TeamNeverHadSprintException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json(TeamView::fromTeam($team));
    }

    #[Route('/{id}/reactivate', name: 'api_team_reactivate', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function reactivate(int $id): JsonResponse
    {
        $team = $this->teams->find($id);
        if (null === $team) {
            return $this->notFound();
        }

        $this->teams->reactivate($team);

        return $this->json(TeamView::fromTeam($team));
    }

    private function notFound(): JsonResponse
    {
        return $this->json(['error' => self::NOT_FOUND], Response::HTTP_NOT_FOUND);
    }
}
