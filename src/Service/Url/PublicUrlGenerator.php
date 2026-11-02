<?php

namespace App\Service\Url;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;

/**
 * Absolute URLs sent outside the application (links in emails), always based on
 * DEFAULT_URI (framework.router.default_uri) and never on the current request:
 * a link built from the request's Host header could be poisoned by the caller
 * (e.g. invitation or password-reset links pointing to another domain).
 */
final class PublicUrlGenerator
{
    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        #[Autowire(env: 'DEFAULT_URI')]
        private readonly string $defaultUri,
    ) {
    }

    /**
     * Absolute URL of a page of the SPA (route "app_spa"), e.g. "invitations/<token>".
     */
    public function spaPage(string $path): string
    {
        return $this->generate('app_spa', ['path' => ltrim($path, '/')]);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function generate(string $route, array $parameters = []): string
    {
        $requestContext = $this->urlGenerator->getContext();
        $this->urlGenerator->setContext(RequestContext::fromUri($this->defaultUri));

        try {
            return $this->urlGenerator->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
        } finally {
            $this->urlGenerator->setContext($requestContext);
        }
    }
}
