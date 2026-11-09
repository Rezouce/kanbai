<?php

namespace App\Controller\Api;

use App\Entity\Developer;
use App\Service\Developer\TeamSelection;
use App\Service\Team\TeamManagement;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The team selected by the authenticated developer, kept across logins.
 */
final class SelectedTeamController extends AbstractController
{
    /**
     * Body {"teamId": int|null}: 204, null clears the selection. 422 {"error"} when teamId is
     * absent, not an integer or null, or the team is archived; 404 {"error"} for an unknown team. Nothing changes on error.
     */
    #[Route('/api/me/selected-team', name: 'api_me_selected_team', methods: ['PUT'], format: 'json')]
    public function select(
        Request $request,
        #[CurrentUser] Developer $developer,
        TeamManagement $teams,
        TeamSelection $selection,
    ): Response {
        // The DTO cannot tell an absent "teamId" from null: the payload bag can.
        $body = $request->getPayload();
        if (!$body->has('teamId')) {
            return $this->json(['error' => 'The "teamId" field is required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // get() refuses non-scalar values with a 400: read the raw value to answer 422.
        $teamId = $body->all()['teamId'];
        if (null !== $teamId && !\is_int($teamId)) {
            return $this->json(['error' => 'The "teamId" field must be an integer or null.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $team = null;
        if (null !== $teamId) {
            $team = $teams->find($teamId);
            if (null === $team) {
                return $this->json(['error' => 'Team not found.'], Response::HTTP_NOT_FOUND);
            }
            if ($team->isArchived()) {
                return $this->json(['error' => 'An archived team cannot be selected.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        $selection->select($developer, $team);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /**
     * 200 {"selectedTeamId": int|null}.
     */
    #[Route('/api/me/preferences', name: 'api_me_preferences', methods: ['GET'], format: 'json')]
    public function preferences(#[CurrentUser] Developer $developer): JsonResponse
    {
        $team = $developer->getSelectedTeam();

        // A team archived without the archiving service still counts as "no team selected".
        return $this->json(['selectedTeamId' => null !== $team && !$team->isArchived() ? $team->getId() : null]);
    }
}
