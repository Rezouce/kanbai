<?php

namespace App\Tests\Functional\Health;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class HealthControllerTest extends WebTestCase
{
    public function testHealthEndpointReportsApplicationAndDatabaseAsOk(): void
    {
        $client = static::createClient();

        $client->request('GET', '/api/health');

        self::assertResponseIsSuccessful();
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        $payload = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(['status' => 'ok', 'database' => 'ok'], $payload);
    }

    public function testHealthEndpointOnlyAcceptsGet(): void
    {
        $client = static::createClient();

        $client->request('POST', '/api/health');

        self::assertResponseStatusCodeSame(405);
    }
}
