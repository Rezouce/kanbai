<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves the Vue SPA shell (built by Vite into public/build) for every
 * non-API GET route, so that client-side routing works on page reload.
 */
final class SpaController extends AbstractController
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/public/build/index.html')]
        private readonly string $indexFile,
    ) {
    }

    #[Route(
        '/{path}',
        name: 'app_spa',
        requirements: ['path' => '(?!api(?:/|$)|mcp(?:/|$)|_(?:profiler|wdt|error)(?:/|$)|build/).*'],
        defaults: ['path' => ''],
        methods: ['GET'],
        priority: -100,
    )]
    public function __invoke(): Response
    {
        if (!is_file($this->indexFile)) {
            return new Response(
                '<!DOCTYPE html><html><body><p>Frontend not built. Run <code>npm run build</code> in <code>frontend/</code>, or use the Vite dev server (<code>npm run dev</code>).</p></body></html>',
                Response::HTTP_SERVICE_UNAVAILABLE,
                ['Content-Type' => 'text/html; charset=UTF-8'],
            );
        }

        $response = new BinaryFileResponse($this->indexFile);
        $response->headers->set('Content-Type', 'text/html; charset=UTF-8');
        // The shell references hashed assets; it must always be revalidated.
        $response->headers->set('Cache-Control', 'no-cache');

        return $response;
    }
}
