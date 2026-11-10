<?php

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * TASK 132: CSRF defense in depth. A mutating request (POST, PUT, PATCH, DELETE) on /api that carries a body
 * (raw content, form fields or uploaded files) must declare "Content-Type: application/json": the types a
 * cross-site HTML form can send (urlencoded, multipart, text/plain) are refused with 415 before any controller
 * runs. A cross-origin page can only send application/json after a CORS preflight, which the API never grants.
 *
 * Priority 0: after the router (32, needs "_route") and after the firewall (8), so that an anonymous caller gets
 * the usual 401 on protected routes and learns nothing more; public routes (e.g. registration) are still covered.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 0)]
final class JsonOnlyMutatingRequestListener
{
    private const array MUTATING_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /** Routes that accept multipart forms by design (uploads). */
    private const array EXEMPTED_ROUTES = [
        'api_task_attachment_add',
        'api_attachment_replace',
        'api_comment_attachment_add',
        'api_me_avatar_update',
        'api_invitation_accept',
    ];

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (!\in_array($request->getMethod(), self::MUTATING_METHODS, true)
            || !str_starts_with($request->getPathInfo(), '/api/')
            || \in_array($request->attributes->get('_route'), self::EXEMPTED_ROUTES, true)
            || !$this->carriesBody($request)
            || $this->isJson($request)
        ) {
            return;
        }

        $event->setResponse(new JsonResponse(
            ['error' => 'Content-Type must be application/json.'],
            Response::HTTP_UNSUPPORTED_MEDIA_TYPE,
        ));
    }

    private function carriesBody(Request $request): bool
    {
        return '' !== $request->getContent()
            || \count($request->request->all()) > 0
            || \count($request->files->all()) > 0;
    }

    private function isJson(Request $request): bool
    {
        $mediaType = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'), 2)[0]));

        return 'application/json' === $mediaType;
    }
}
