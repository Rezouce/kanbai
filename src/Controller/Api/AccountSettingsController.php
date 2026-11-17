<?php

namespace App\Controller\Api;

use App\Dto\AccountUpdateRequest;
use App\Entity\Developer;
use App\Service\Developer\AccountSettings;
use App\Service\Developer\AvatarStorage;
use App\Service\Developer\DeveloperViewFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\MapUploadedFile;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Account settings of the authenticated developer. Only the name and the avatar can be
 * changed: there is deliberately no route changing the email or the MCP token.
 */
final class AccountSettingsController extends AbstractController
{
    #[Route('/api/me', name: 'api_me_update', methods: ['PATCH'], format: 'json')]
    public function update(
        #[CurrentUser] Developer $developer,
        #[MapRequestPayload] AccountUpdateRequest $request,
        AccountSettings $settings,
        DeveloperViewFactory $views,
    ): JsonResponse {
        try {
            $settings->rename($developer, $request->name);
        } catch (ValidationFailedException $e) {
            return $this->json($e->getViolations(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($views->create($developer));
    }

    /**
     * Replaces the avatar (multipart/form-data, image file field "avatar").
     */
    #[Route('/api/me/avatar', name: 'api_me_avatar_update', methods: ['POST'], format: 'json')]
    public function updateAvatar(
        #[CurrentUser] Developer $developer,
        #[MapUploadedFile(new Assert\Image(mimeTypes: AvatarStorage::MIME_TYPES))] UploadedFile $avatar,
        AccountSettings $settings,
        DeveloperViewFactory $views,
    ): JsonResponse {
        try {
            $settings->replaceAvatar($developer, $avatar);
        } catch (ValidationFailedException $e) {
            return $this->json($e->getViolations(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($views->create($developer));
    }

    /**
     * Profile plus the clear MCP token (read-only): the only response exposing the token.
     */
    #[Route('/api/me/settings', name: 'api_me_settings', methods: ['GET'])]
    public function show(#[CurrentUser] Developer $developer, AccountSettings $settings): JsonResponse
    {
        return $this->json($settings->settings($developer));
    }
}
