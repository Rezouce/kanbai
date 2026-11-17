<?php

namespace App\Controller\Api;

use App\Domain\PasswordReset\Exception\InvalidResetTokenException;
use App\Dto\NewPasswordRequest;
use App\Dto\PasswordResetRequest;
use App\Message\RequestPasswordReset;
use App\Service\PasswordReset\PasswordResetRateLimiter;
use App\Service\PasswordReset\PasswordResetter;
use App\Service\PasswordReset\PasswordResetTokenResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Password reset by email link (TASK 015). All routes are public (see access_control
 * in security.yaml): the developer has forgotten their password.
 */
final class PasswordResetController extends AbstractController
{
    private const string NOT_FOUND = 'Password reset link not found or no longer valid.';
    private const string TOKEN = '[A-Za-z0-9_-]+';

    /**
     * Always 202 with the same body for a valid email (no account enumeration): the
     * request is only queued, see App\Message\RequestPasswordReset.
     */
    #[Route('/api/password-resets', name: 'api_password_reset_request', methods: ['POST'], format: 'json')]
    public function request(
        #[MapRequestPayload] PasswordResetRequest $request,
        Request $httpRequest,
        MessageBusInterface $bus,
        PasswordResetRateLimiter $rateLimiter,
    ): JsonResponse {
        // Beyond the limits (per email and per IP): dropped silently, same answer.
        if ($rateLimiter->consume($request->email, $httpRequest->getClientIp())) {
            $bus->dispatch(new RequestPasswordReset($request->email));
        }

        return $this->json(
            ['message' => 'If an active account uses this email, a password reset link has been sent to it.'],
            Response::HTTP_ACCEPTED,
        );
    }

    #[Route('/api/password-resets/{token}', name: 'api_password_reset_show', requirements: ['token' => self::TOKEN], methods: ['GET'], format: 'json')]
    public function show(string $token, PasswordResetTokenResolver $resolver): JsonResponse
    {
        if (null === $resolver->findUsable($token)) {
            return $this->json(['error' => self::NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        return $this->json(['valid' => true]);
    }

    /**
     * Replaces the password (JSON {"password"}). The developer is not logged in.
     */
    #[Route('/api/password-resets/{token}', name: 'api_password_reset_reset', requirements: ['token' => self::TOKEN], methods: ['POST'], format: 'json')]
    public function reset(
        string $token,
        #[MapRequestPayload(mapWhenEmpty: true)] NewPasswordRequest $request,
        PasswordResetter $resetter,
    ): Response {
        try {
            $resetter->reset($token, $request->password);
        } catch (InvalidResetTokenException) {
            return $this->json(['error' => self::NOT_FOUND], Response::HTTP_NOT_FOUND);
        } catch (ValidationFailedException $e) {
            return $this->json($e->getViolations(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
