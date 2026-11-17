<?php

namespace App\Controller\Api;

use App\Domain\Developer\Exception\CannotDeactivateSelfException;
use App\Entity\Developer;
use App\Repository\DeveloperRepository;
use App\Service\Developer\AccountActivation;
use App\Service\Developer\AvatarStorage;
use App\Service\Developer\DeveloperViewFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Developers (authenticated, see access_control in security.yaml). Any developer may
 * deactivate/reactivate any other account (logic in App\Service\Developer\AccountActivation).
 */
final class DeveloperController extends AbstractController
{
    private const string NOT_FOUND = 'Developer not found.';

    public function __construct(
        private readonly DeveloperRepository $developers,
        private readonly DeveloperViewFactory $views,
    ) {
    }

    /**
     * Every developer, deactivated ones included (histories), ordered by name.
     */
    #[Route('/api/developers', name: 'api_developer_list', methods: ['GET'], format: 'json')]
    public function list(): JsonResponse
    {
        return $this->json(array_map($this->views->createWithStatus(...), $this->developers->findAllOrderedByName()));
    }

    /**
     * Active developers only: the candidates for new assignments.
     */
    #[Route('/api/developers/assignable', name: 'api_developer_assignable', methods: ['GET'], format: 'json')]
    public function assignable(): JsonResponse
    {
        return $this->json(array_map($this->views->createWithStatus(...), $this->developers->findAllOrderedByName(includeInactive: false)));
    }

    /**
     * Idempotent; 409 {"error"} when deactivating oneself.
     */
    #[Route('/api/developers/{id}/deactivate', name: 'api_developer_deactivate', requirements: ['id' => Requirement::DIGITS], methods: ['POST'], format: 'json')]
    public function deactivate(int $id, #[CurrentUser] Developer $actor, AccountActivation $activation): JsonResponse
    {
        $target = $this->developers->find($id);
        if (null === $target) {
            return $this->notFound();
        }

        try {
            $activation->deactivate($target, $actor);
        } catch (CannotDeactivateSelfException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json($this->views->createWithStatus($target));
    }

    /**
     * Idempotent.
     */
    #[Route('/api/developers/{id}/reactivate', name: 'api_developer_reactivate', requirements: ['id' => Requirement::DIGITS], methods: ['POST'], format: 'json')]
    public function reactivate(int $id, #[CurrentUser] Developer $actor, AccountActivation $activation): JsonResponse
    {
        $target = $this->developers->find($id);
        if (null === $target) {
            return $this->notFound();
        }

        $activation->reactivate($target, $actor);

        return $this->json($this->views->createWithStatus($target));
    }

    /**
     * The avatar image of a developer (any authenticated developer may see it, deactivated
     * developers' avatars included).
     */
    #[Route('/api/developers/{id}/avatar', name: 'api_developer_avatar', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function avatar(int $id, Request $request, AvatarStorage $avatars): Response
    {
        $reference = $this->developers->find($id)?->getAvatar();
        $path = null === $reference ? null : $avatars->path($reference);
        if (null === $path) {
            return $this->json(['error' => 'Avatar not found.'], Response::HTTP_NOT_FOUND);
        }

        // Content-Type guessed from the content. The URL is stable while the avatar can be
        // replaced: private + no-cache, revalidated every time with the content ETag (304).
        $response = new BinaryFileResponse($path, public: false, autoEtag: true);
        $response->headers->addCacheControlDirective('no-cache');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // Display only: even an active file (e.g. an SVG stored before formats were
        // restricted) opened directly cannot run scripts nor load anything.
        $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
        $response->isNotModified($request);

        return $response;
    }

    private function notFound(): JsonResponse
    {
        return $this->json(['error' => self::NOT_FOUND], Response::HTTP_NOT_FOUND);
    }
}
