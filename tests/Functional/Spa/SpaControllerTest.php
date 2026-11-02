<?php

namespace App\Tests\Functional\Spa;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SpaControllerTest extends WebTestCase
{
    public function testFrontendRoutesServeTheSpaShell(): void
    {
        $client = static::createClient();
        $built = is_file(\dirname(__DIR__, 3).'/public/build/index.html');

        foreach (['/', '/teams/42/board'] as $url) {
            $client->request('GET', $url);

            self::assertResponseStatusCodeSame($built ? 200 : 503, $url);
            self::assertResponseHeaderSame('Content-Type', 'text/html; charset=UTF-8');
            if ($built) {
                self::assertStringContainsString('id="app"', (string) $client->getInternalResponse()->getContent());
            }
        }
    }

    public function testUnknownApiRoutesAreNotServedBySpa(): void
    {
        $client = static::createClient();

        $client->request('GET', '/api/does-not-exist');

        self::assertResponseStatusCodeSame(404);
    }
}
