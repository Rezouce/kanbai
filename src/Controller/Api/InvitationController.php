<?php

namespace App\Controller\Api;

use App\Domain\Invitation\Exception\EmailAlreadyRegisteredException;
use App\Dto\InvitationRequest;
use App\Dto\InvitationView;
use App\Entity\Developer;
use App\Service\Invitation\InvitationResolver;
use App\Service\Invitation\InvitationSender;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Developer invitations. Creating one requires a session; reading one by its token is
 * public (account creation page of the invitee), see access_control in security.yaml.
 */
final class InvitationController extends AbstractController
{
    #[Route('/api/invitations', name: 'api_invitation_create', methods: ['POST'])]
    public function create(
        #[CurrentUser] Developer $developer,
        #[MapRequestPayload] InvitationRequest $request,
        InvitationSender $sender,
    ): JsonResponse {
        try {
            $issued = $sender->invite($developer, $request->email);
        } catch (EmailAlreadyRegisteredException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json(InvitationView::fromInvitation($issued->invitation), Response::HTTP_CREATED);
    }

    #[Route('/api/invitations/{token}', name: 'api_invitation_show', methods: ['GET'])]
    public function show(string $token, InvitationResolver $resolver): JsonResponse
    {
        $invitation = $resolver->findPendingByToken($token);
        if (null === $invitation) {
            return $this->json(['error' => 'Invitation not found or no longer valid.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json(['email' => $invitation->getEmail()]);
    }
}
