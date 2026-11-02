<?php

namespace App\Controller\Api;

use App\Dto\TeamView;
use App\Entity\Team;
use App\Repository\DeveloperRepository;
use App\Repository\TeamRepository;
use App\Service\Developer\DeveloperViewFactory;
use App\Service\Team\TeamMembership;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Team memberships (authenticated, see access_control in security.yaml). Any developer
 * may change anyone's memberships in any team, without being a member. Logic in
 * App\Service\Team\TeamMembership. Members use the DeveloperStatusView JSON, teams the
 * TeamView JSON.
 */
#[Route(format: 'json')]
final class TeamMembershipController extends AbstractController
{
    private const string TEAM_NOT_FOUND = 'Team not found.';
    private const string DEVELOPER_NOT_FOUND = 'Developer not found.';

    public function __construct(
        private readonly TeamMembership $membership,
        private readonly TeamRepository $teams,
        private readonly DeveloperRepository $developers,
        private readonly DeveloperViewFactory $views,
    ) {
    }

    /**
     * Members ordered by name, deactivated ones included; archived teams too.
     */
    #[Route('/api/teams/{teamId}/members', name: 'api_team_member_list', requirements: ['teamId' => Requirement::DIGITS], methods: ['GET'])]
    public function members(int $teamId): JsonResponse
    {
        $team = $this->teams->find($teamId);
        if (null === $team) {
            return $this->notFound(self::TEAM_NOT_FOUND);
        }

        return $this->membersResponse($team);
    }

    /**
     * Idempotent; 200 with the updated member list.
     */
    #[Route('/api/teams/{teamId}/members/{developerId}', name: 'api_team_member_add', requirements: ['teamId' => Requirement::DIGITS, 'developerId' => Requirement::DIGITS], methods: ['PUT'])]
    public function add(int $teamId, int $developerId): JsonResponse
    {
        $team = $this->teams->find($teamId);
        if (null === $team) {
            return $this->notFound(self::TEAM_NOT_FOUND);
        }
        $developer = $this->developers->find($developerId);
        if (null === $developer) {
            return $this->notFound(self::DEVELOPER_NOT_FOUND);
        }

        $this->membership->add($team, $developer);

        return $this->membersResponse($team);
    }

    /**
     * Idempotent (not a member: 204 too).
     */
    #[Route('/api/teams/{teamId}/members/{developerId}', name: 'api_team_member_remove', requirements: ['teamId' => Requirement::DIGITS, 'developerId' => Requirement::DIGITS], methods: ['DELETE'])]
    public function remove(int $teamId, int $developerId): Response
    {
        $team = $this->teams->find($teamId);
        if (null === $team) {
            return $this->notFound(self::TEAM_NOT_FOUND);
        }
        $developer = $this->developers->find($developerId);
        if (null === $developer) {
            return $this->notFound(self::DEVELOPER_NOT_FOUND);
        }

        $this->membership->remove($team, $developer);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /**
     * Teams of the developer (archived ones included) ordered by name.
     */
    #[Route('/api/developers/{developerId}/teams', name: 'api_developer_team_list', requirements: ['developerId' => Requirement::DIGITS], methods: ['GET'])]
    public function teamsOf(int $developerId): JsonResponse
    {
        $developer = $this->developers->find($developerId);
        if (null === $developer) {
            return $this->notFound(self::DEVELOPER_NOT_FOUND);
        }

        return $this->json(array_map(TeamView::fromTeam(...), $this->membership->teamsOf($developer)));
    }

    private function membersResponse(Team $team): JsonResponse
    {
        return $this->json(array_map($this->views->createWithStatus(...), $this->membership->members($team)));
    }

    private function notFound(string $message): JsonResponse
    {
        return $this->json(['error' => $message], Response::HTTP_NOT_FOUND);
    }
}
