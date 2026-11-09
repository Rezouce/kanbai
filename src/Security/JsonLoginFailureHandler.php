<?php

namespace App\Security;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Failure of POST /api/login: JSON {"error"}, 429 (with Retry-After) when the login throttling
 * refuses the attempt, 401 for every other failure (wrong credentials, deactivated account).
 * Same messages as the json_login default.
 */
final readonly class JsonLoginFailureHandler implements AuthenticationFailureHandlerInterface
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $message = $this->translator->trans($exception->getMessageKey(), $exception->getMessageData(), 'security');

        if (!$exception instanceof TooManyLoginAttemptsAuthenticationException) {
            return new JsonResponse(['error' => $message], Response::HTTP_UNAUTHORIZED);
        }

        $response = new JsonResponse(['error' => $message], Response::HTTP_TOO_MANY_REQUESTS);
        $minutes = (int) ($exception->getMessageData()['%minutes%'] ?? 0);
        if ($minutes > 0) {
            $response->headers->set('Retry-After', (string) ($minutes * 60));
        }

        return $response;
    }
}
