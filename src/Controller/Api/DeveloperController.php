<?php

namespace App\Controller\Api;

use App\Repository\DeveloperRepository;
use App\Service\Developer\AvatarStorage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Developers (authenticated, see access_control in security.yaml).
 */
final class DeveloperController extends AbstractController
{
    /**
     * The avatar image of a developer (any authenticated developer may see it).
     */
    #[Route('/api/developers/{id}/avatar', name: 'api_developer_avatar', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function avatar(int $id, Request $request, DeveloperRepository $developers, AvatarStorage $avatars): Response
    {
        $reference = $developers->find($id)?->getAvatar();
        $path = null === $reference ? null : $avatars->path($reference);
        if (null === $path) {
            return $this->json(['error' => 'Avatar not found.'], Response::HTTP_NOT_FOUND);
        }

        // Content-Type guessed from the content. The URL is stable while the avatar can be
        // replaced: private + no-cache, revalidated every time with the content ETag (304).
        $response = new BinaryFileResponse($path, public: false, autoEtag: true);
        $response->headers->addCacheControlDirective('no-cache');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->isNotModified($request);

        return $response;
    }
}
