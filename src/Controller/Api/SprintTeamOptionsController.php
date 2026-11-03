<?php

namespace App\Controller\Api;

use App\Entity\Developer;
use App\Service\Sprint\SprintTeamOption;
use App\Service\Sprint\SprintTeamSelection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Teams offered when starting a sprint (authenticated). Logic in
 * App\Service\Sprint\SprintTeamSelection.
 */
final class SprintTeamOptionsController extends AbstractController
{
    public function __construct(private readonly SprintTeamSelection $selection)
    {
    }

    /**
     * 200 [{"id", "name", "member", "hasActiveSprint"}]: active teams, the developer's ones first.
     */
    #[Route('/api/sprints/team-options', name: 'api_sprint_team_options', methods: ['GET'], format: 'json')]
    public function list(#[CurrentUser] Developer $developer): JsonResponse
    {
        return $this->json(array_map(
            static fn (SprintTeamOption $option): array => [
                'id' => $option->team->getId(),
                'name' => $option->team->getName(),
                'member' => $option->member,
                'hasActiveSprint' => $option->hasActiveSprint,
            ],
            $this->selection->options($developer),
        ));
    }
}
