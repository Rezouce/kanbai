<?php

namespace App\Tests\Functional\Security;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Every /api/* route requires authentication, except /api/login and /api/health;
 * the SPA shell (non-/api paths) stays public.
 */
final class AccessControlTest extends WebTestCase
{
    public function testHealthStaysPublic(): void
    {
        $client = static::createClient();

        $client->request('GET', '/api/health');

        self::assertResponseStatusCodeSame(200);
    }

    public function testLoginEndpointIsReachableAnonymously(): void
    {
        $client = static::createClient();

        $client->jsonRequest('POST', '/api/login', ['email' => 'nobody@example.com', 'password' => 'whatever']);

        // Reached the authenticator (credentials refused), not blocked by access control.
        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $payload = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('error', $payload);
    }

    public function testProtectedApiRouteAnswers401JsonWithoutRedirect(): void
    {
        $client = static::createClient();

        $client->request('GET', '/api/me');

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertFalse($client->getResponse()->headers->has('Location'));
    }

    public function testSpaShellStaysPublic(): void
    {
        $client = static::createClient();
        $built = is_file(\dirname(__DIR__, 3).'/public/build/index.html');

        foreach (['/', '/login', '/teams/42/board'] as $url) {
            $client->request('GET', $url);

            self::assertResponseStatusCodeSame($built ? 200 : 503, $url);
            self::assertFalse($client->getResponse()->headers->has('Location'), $url);
        }
    }
}
