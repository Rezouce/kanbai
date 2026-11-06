<?php

namespace App\Tests\Functional\Spa;

use App\Controller\SpaController;
use App\Entity\Developer;
use App\Service\Developer\DeveloperRegistration;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\RouterInterface;

/**
 * TASK 079: Symfony serves the SPA shell for every frontend route (section URLs reloaded in the
 * browser), but never for /api, /mcp or the dev tools (/_profiler, /_wdt).
 *
 * The shell file is replaced by a fixture so that the test does not depend on `npm run build`.
 */
final class SpaRoutingTest extends WebTestCase
{
    private string $shellFile;

    /** Random marker of the fixture shell (never in the source, which error pages may quote). */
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
    }

    protected function tearDown(): void
    {
        @unlink($this->shellFile);
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function frontendRoutes(): iterable
    {
        yield 'root' => ['/'];
        yield 'backlog' => ['/backlog'];
        yield 'kanban' => ['/kanban'];
        yield 'closed sprints' => ['/sprints/closed'];
        yield 'teams' => ['/teams'];
        yield 'projects' => ['/projects'];
        yield 'task types' => ['/types'];
        yield 'account settings' => ['/account'];
        yield 'with query string' => ['/kanban?project=3&status=todo'];
    }

    #[DataProvider('frontendRoutes')]
    public function testFrontendRouteServesTheShell(string $url): void
    {
        $client = $this->clientServingFixtureShell();

        $client->request('GET', $url);

        self::assertResponseStatusCodeSame(200, $url);
        self::assertResponseHeaderSame('Content-Type', 'text/html; charset=UTF-8');
        self::assertFalse($client->getResponse()->headers->has('Location'), $url);
        self::assertStringContainsString($this->marker, $this->content($client), $url);
    }

    #[DataProvider('frontendRoutes')]
    public function testFrontendRouteIsMatchedByTheSpaRoute(string $url): void
    {
        $parameters = $this->router()->match((string) parse_url($url, \PHP_URL_PATH));

        self::assertSame('app_spa', $parameters['_route'], $url);
    }

    public function testShellIsServedAnonymouslyOnASectionUrl(): void
    {
        // Authentication is handled by the SPA itself (GET /api/me): a reload never redirects.
        $client = $this->clientServingFixtureShell();

        $client->request('GET', '/sprints/closed');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('id="app"', $this->content($client));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reservedPaths(): iterable
    {
        yield 'api root' => ['/api'];
        yield 'unknown api route' => ['/api/does-not-exist'];
        yield 'nested unknown api route' => ['/api/backlog/kanban'];
        yield 'mcp endpoint' => ['/mcp'];
        yield 'unknown mcp sub-route' => ['/mcp/does-not-exist'];
        yield 'profiler' => ['/_profiler'];
        yield 'profiler token' => ['/_profiler/abc123'];
        yield 'web debug toolbar' => ['/_wdt/abc123'];
    }

    #[DataProvider('reservedPaths')]
    public function testReservedPathIsNeverMatchedByTheSpaRoute(string $path): void
    {
        try {
            $parameters = $this->router()->match($path);
        } catch (ResourceNotFoundException|MethodNotAllowedException) {
            $this->addToAssertionCount(1);

            return;
        }

        self::assertNotSame('app_spa', $parameters['_route'], $path);
    }

    #[DataProvider('reservedPaths')]
    public function testReservedPathNeverAnswersTheShell(string $path): void
    {
        $client = $this->clientServingFixtureShell();

        $client->request('GET', $path);

        self::assertStringNotContainsString($this->marker, $this->content($client), $path.' must not answer the SPA shell');
        self::assertNotSame(200, $client->getResponse()->getStatusCode(), $path);
    }

    public function testUnknownApiRouteAnswers404ToAnAuthenticatedDeveloperInsteadOfTheShell(): void
    {
        $client = $this->clientServingFixtureShell();
        $client->loginUser($this->persistedDeveloper());

        $client->request('GET', '/api/does-not-exist');

        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString($this->marker, $this->content($client));
    }

    private function clientServingFixtureShell(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();
        $controller = new SpaController($this->shellFile);
        $controller->setContainer(static::getContainer());
        static::getContainer()->set(SpaController::class, $controller);

        return $client;
    }

    private function router(): RouterInterface
    {
        self::bootKernel();

        return static::getContainer()->get(RouterInterface::class);
    }

    private function content(KernelBrowser $client): string
    {
        $response = $client->getResponse();
        if ($response instanceof BinaryFileResponse) {
            return (string) file_get_contents($response->getFile()->getPathname());
        }

        return (string) $client->getInternalResponse()->getContent();
    }

    private function persistedDeveloper(): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register('spa-routing@example.com', 'Spa Routing', 'correct horse battery staple');
    }
}
