<?php

namespace App\Controller\Api;

use App\Domain\Developer\Exception\DuplicateEmailException;
use App\Domain\Invitation\Exception\EmailAlreadyRegisteredException;
use App\Domain\Invitation\Exception\InvitationNotFoundException;
use App\Dto\InvitationAcceptanceRequest;
use App\Dto\InvitationRequest;
use App\Dto\InvitationView;
use App\Entity\Developer;
use App\Service\Developer\AvatarStorage;
use App\Service\Developer\DeveloperViewFactory;
use App\Service\Invitation\InvitationAcceptance;
use App\Service\Invitation\InvitationResolver;
use App\Service\Invitation\InvitationSender;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\MapUploadedFile;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Developer invitations. Creating one requires a session; reading one by its token and
 * accepting it are public (account creation page of the invitee), see access_control
 * in security.yaml.
 */
final class InvitationController extends AbstractController
{
    private const string NOT_FOUND = 'Invitation not found or no longer valid.';

    #[Route('/api/invitations', name: 'api_invitation_create', methods: ['POST'], format: 'json')]
    public function create(
        #[CurrentUser] Developer $developer,
        #[MapRequestPayload] InvitationRequest $request,
        InvitationSender $sender,
    ): JsonResponse {
        try {
            $issued = $sender->invite($developer, $request->email);
        } catch (EmailAlreadyRegisteredException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        } catch (TransportExceptionInterface) {
            // The transport's message may expose internals (host, credentials): not forwarded.
            return $this->json(
                ['error' => 'The invitation email could not be sent. Please try again later.'],
                Response::HTTP_SERVICE_UNAVAILABLE,
            );
        }

        return $this->json(InvitationView::fromInvitation($issued->invitation), Response::HTTP_CREATED);
    }

    #[Route('/api/invitations/{token}', name: 'api_invitation_show', methods: ['GET'], format: 'json')]
    public function show(string $token, InvitationResolver $resolver): JsonResponse
    {
        $invitation = $resolver->findPendingByToken($token);
        if (null === $invitation) {
            return $this->json(['error' => self::NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        return $this->json(['email' => $invitation->getEmail()]);
    }

    /**
     * Creates the invitee's account (multipart/form-data: "name", "password", optional
     * "avatar" image). The account email is the invitation's; the invitee is not logged in.
     */
    #[Route('/api/invitations/{token}/accept', name: 'api_invitation_accept', methods: ['POST'], format: 'json')]
    public function accept(
        string $token,
        #[MapRequestPayload(acceptFormat: 'form', mapWhenEmpty: true)] InvitationAcceptanceRequest $request,
        InvitationAcceptance $acceptance,
        DeveloperViewFactory $views,
        #[MapUploadedFile(new Assert\Image(mimeTypes: AvatarStorage::MIME_TYPES))] ?UploadedFile $avatar = null,
    ): JsonResponse {
        try {
            $developer = $acceptance->accept($token, $request->name, $request->password, $avatar);
        } catch (InvitationNotFoundException) {
            return $this->json(['error' => self::NOT_FOUND], Response::HTTP_NOT_FOUND);
        } catch (ValidationFailedException $e) {
            return $this->json($e->getViolations(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (DuplicateEmailException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json($views->create($developer), Response::HTTP_CREATED);
    }
}
