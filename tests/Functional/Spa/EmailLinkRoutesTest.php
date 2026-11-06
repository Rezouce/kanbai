<?php

namespace App\Tests\Functional\Spa;

use App\Controller\SpaController;
use App\Entity\Developer;
use App\Service\Developer\DeveloperRegistration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\RouterInterface;

/**
 * TASK 080: the links emailed by the backend (invitation, password reset) open real pages of the SPA.
 *
 * Contract checked here, for each emailed link:
 * - it is an absolute URL under DEFAULT_URI, identical in the text and HTML bodies;
 * - Symfony serves the SPA shell for it (route "app_spa", 200, no redirect);
 * - its path matches a route declared in the frontend router (frontend/src/router.ts or
 *   frontend/src/router/*.ts), other than the root and the catch-all; that route captures the token
 *   in a ":token" parameter;
 * - the captured token is the one the API accepts (GET /api/invitations/{token},
 *   GET /api/password-resets/{token}), and the reset link works only once.
 *
 * The shell file is replaced by a fixture so that the test does not depend on `npm run build`.
 */
final class EmailLinkRoutesTest extends WebTestCase
{
    private const string PASSWORD = 'correct horse battery staple';
    private const string NEW_PASSWORD = 'N3w-password-2026!';

    private KernelBrowser $client;
    private string $shellFile;
    private string $marker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marker = 'shell-'.bin2hex(random_bytes(8));
        $this->shellFile = (string) tempnam(sys_get_temp_dir(), 'kanbai-shell-');
        file_put_contents(
            $this->shellFile,
            '<!DOCTYPE html><html><body><div id="app"></div><!-- '.$this->marker.' --></body></html>',
        );

        $this->client = static::createClient();
        $this->client->disableReboot();
        $controller = new SpaController($this->shellFile);
        $controller->setContainer(static::getContainer());
        static::getContainer()->set(SpaController::class, $controller);
    }

    protected function tearDown(): void
    {
        @unlink($this->shellFile);
        parent::tearDown();
    }

    public function testInvitationLinkOpensTheAccountCreationRouteOfTheSpa(): void
    {
        $this->client->loginUser($this->registerDeveloper('alice@example.com', 'Alice'));

        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'carol@example.com']);
        self::assertResponseStatusCodeSame(201);

        $link = $this->linkFrom($this->lastEmail());
        $token = $this->assertLinkMatchesAFrontendRoute($link);
        $this->assertLinkServesTheShell($link);

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/invitations/'.$token);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('carol@example.com', $this->responseJson()['email'] ?? null);
    }

    public function testPasswordResetLinkOpensTheNewPasswordRouteOfTheSpaAndWorksOnce(): void
    {
        $this->registerDeveloper('bob@example.com', 'Bob');

        $this->client->jsonRequest('POST', '/api/password-resets', ['email' => 'bob@example.com']);
        self::assertResponseStatusCodeSame(202);

        $link = $this->linkFrom($this->lastEmail());
        $token = $this->assertLinkMatchesAFrontendRoute($link);
        $this->assertLinkServesTheShell($link);

        $this->client->request('GET', '/api/password-resets/'.$token);
        self::assertResponseStatusCodeSame(200);

        $this->client->jsonRequest('POST', '/api/password-resets/'.$token, ['password' => self::NEW_PASSWORD]);
        self::assertResponseStatusCodeSame(204);

        // The page reopened from the same email: the link is refused.
        $this->client->request('GET', '/api/password-resets/'.$token);
        self::assertResponseStatusCodeSame(404);
        $this->client->jsonRequest('POST', '/api/password-resets/'.$token, ['password' => 'Another-password-2026!']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testFrontendRouterDeclaresARouteForEachEmailedPage(): void
    {
        $routes = $this->frontendRoutePatterns();

        self::assertNotEmpty($this->matchingFrontendRoutes($routes, '/invitations/'.str_repeat('a', 43)), 'No SPA route for the invitation link.');
        self::assertNotEmpty($this->matchingFrontendRoutes($routes, '/reset-password/'.str_repeat('a', 43)), 'No SPA route for the password reset link.');
    }

    /**
     * Asserts the path of the link matches a route of the frontend router and returns the ":token" it captures.
     */
    private function assertLinkMatchesAFrontendRoute(string $link): string
    {
        $base = rtrim($this->defaultUri(), '/');
        self::assertStringStartsWith($base.'/', $link, 'Emailed links must be absolute URLs under DEFAULT_URI.');

        $path = (string) parse_url($link, \PHP_URL_PATH);
        $basePath = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
        $spaPath = '' === $basePath ? $path : substr($path, \strlen($basePath));

        $matches = $this->matchingFrontendRoutes($this->frontendRoutePatterns(), $spaPath);
        self::assertNotEmpty($matches, \sprintf('The emailed path "%s" matches no route of the frontend router.', $spaPath));

        $withToken = array_values(array_filter($matches, static fn (array $params): bool => isset($params['token'])));
        self::assertNotEmpty($withToken, \sprintf('The frontend route of "%s" must capture the token in a ":token" parameter.', $spaPath));

        return $withToken[0]['token'];
    }

    private function assertLinkServesTheShell(string $link): void
    {
        $path = (string) parse_url($link, \PHP_URL_PATH);

        /** @var RouterInterface $router */
        $router = static::getContainer()->get(RouterInterface::class);
        // Matched as the GET a browser sends when the link is clicked (the router context may still hold
        // the method of a previous request of the test client).
        $context = $router->getContext();
        $previousMethod = $context->getMethod();
        $context->setMethod('GET');
        try {
            self::assertSame('app_spa', $router->match($path)['_route'], $path);
        } finally {
            $context->setMethod($previousMethod);
        }

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(200, $path);
        self::assertFalse($this->client->getResponse()->headers->has('Location'), $path);
        $response = $this->client->getResponse();
        $content = $response instanceof BinaryFileResponse
            ? (string) file_get_contents($response->getFile()->getPathname())
            : (string) $this->client->getInternalResponse()->getContent();
        self::assertStringContainsString($this->marker, $content, $path);
    }

    /**
     * Route paths declared in the frontend router (`path: '...'`), the root and the catch-all excluded.
     *
     * @return list<string>
     */
    private function frontendRoutePatterns(): array
    {
        $frontend = static::getContainer()->getParameter('kernel.project_dir').'/frontend/src';
        $files = array_merge(
            is_file($frontend.'/router.ts') ? [$frontend.'/router.ts'] : [],
            glob($frontend.'/router/*.ts') ?: [],
        );
        self::assertNotEmpty($files, 'The frontend router (frontend/src/router.ts or frontend/src/router/*.ts) is missing.');

        $paths = [];
        foreach ($files as $file) {
            preg_match_all('#\bpath:\s*([\'"`])(/[^\'"`]*)\1#', (string) file_get_contents($file), $found);
            foreach ($found[2] as $path) {
                if ('/' !== $path && !str_contains($path, '(.*)')) {
                    $paths[] = $path;
                }
            }
        }

        return $paths;
    }

    /**
     * @param list<string> $patterns
     *
     * @return list<array<string, string>> parameters captured by each matching route
     */
    private function matchingFrontendRoutes(array $patterns, string $path): array
    {
        $matches = [];
        foreach ($patterns as $pattern) {
            $regex = '#^'.preg_replace_callback(
                '#:([A-Za-z_][A-Za-z0-9_]*)|([^:]+)#',
                static fn (array $m): string => '' !== ($m[1] ?? '') ? '(?P<'.$m[1].'>[^/]+)' : preg_quote($m[2], '#'),
                $pattern,
            ).'/?$#';
            if (1 === preg_match($regex, $path, $params)) {
                $matches[] = array_filter($params, 'is_string', \ARRAY_FILTER_USE_KEY);
            }
        }

        return $matches;
    }

    private function linkFrom(Email $email): string
    {
        $pattern = '#'.preg_quote(rtrim($this->defaultUri(), '/'), '#').'/[^\s"\'<>]+#';

        self::assertSame(1, preg_match($pattern, (string) $email->getTextBody(), $text), 'The text body must contain a link to the application.');
        self::assertSame(1, preg_match($pattern, (string) $email->getHtmlBody(), $html), 'The HTML body must contain a link to the application.');
        self::assertSame($text[0], html_entity_decode($html[0]), 'Text and HTML bodies must carry the same link.');

        return $text[0];
    }

    private function lastEmail(): Email
    {
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);

        return $email;
    }

    private function defaultUri(): string
    {
        $uri = $_SERVER['DEFAULT_URI'] ?? $_ENV['DEFAULT_URI'] ?? getenv('DEFAULT_URI');
        self::assertIsString($uri);

        return $uri;
    }

    private function registerDeveloper(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $developer = $registration->register($email, $name, self::PASSWORD);
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        return $developer;
    }

    /**
     * @return array<string, mixed>
     */
    private function responseJson(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
