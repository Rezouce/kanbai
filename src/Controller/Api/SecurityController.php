<?php

namespace App\Controller\Api;

use App\Entity\Developer;
use App\Service\Developer\DeveloperViewFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Session authentication of the API. Credentials are checked by the firewall
 * (json_login, logout): see config/packages/security.yaml and docs/architecture.md.
 */
final class SecurityController extends AbstractController
{
    /**
     * Reached after json_login authenticated the request (the authenticator only
     * handles JSON requests; a non-JSON one arrives here anonymous).
     */
    #[Route('/api/login', name: 'api_login', methods: ['POST'])]
    public function login(#[CurrentUser] ?Developer $developer, DeveloperViewFactory $views): JsonResponse
    {
        if (null === $developer) {
            return $this->json(['error' => 'Invalid credentials.'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->json($views->create($developer));
    }

    #[Route('/api/me', name: 'api_me', methods: ['GET'])]
    public function me(#[CurrentUser] Developer $developer, DeveloperViewFactory $views): JsonResponse
    {
        return $this->json($views->create($developer));
    }

    /**
     * Intercepted by the firewall's logout listener; never executed.
     */
    #[Route('/api/logout', name: 'api_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Handled by the "logout" key of the main firewall.');
    }
}