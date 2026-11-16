<?php

namespace App\Tests\Functional\Security;

use App\Entity\Developer;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * TASK 173: the personal MCP token ("Authorization: Bearer <token>") of a /mcp request
 * is never written to a profiler profile (dev and test configure the profiler the same
 * way for /mcp). Other requests are still profiled.
 */
final class McpTokenProfilerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testOtherRequestsAreStillProfiled(): void
    {
        $marker = 'probe-'.bin2hex(random_bytes(8));

        $this->client->enableProfiler();
        $this->client->request('GET', '/api/health', server: ['HTTP_X_PROBE' => $marker]);

        $profile = $this->client->getProfile();
        self::assertNotFalse($profile, 'Sanity check: the profiler collects in the test env when enabled.');
        self::assertStringContainsString($marker, self::dump($profile));
    }

    public function testMcpTokenIsNotInTheProfile(): void
    {
        $token = $this->tokenOf($this->register('alice@example.com'));

        $this->client->enableProfiler();
        $this->client->request(
            'POST',
            '/mcp',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json, text/event-stream',
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            ],
            json_encode([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => [
                    'protocolVersion' => '2025-06-18',
                    'capabilities' => new \stdClass(),
                    'clientInfo' => ['name' => 'kanbai-test', 'version' => '1.0.0'],
                ],
            ], \JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        $profile = $this->client->getProfile();
        if ($profile instanceof Profile) {
            self::assertStringNotContainsString($token, self::dump($profile));
        }
        $this->addToAssertionCount(1);
    }

    /**
     * Serialized data of every collector of the profile (collectors that cannot be
     * serialized in the test env, such as the form one, hold no request header).
     */
    private static function dump(Profile $profile): string
    {
        $dump = '';
        foreach ($profile->getCollectors() as $collector) {
            try {
                $dump .= serialize($collector);
            } catch (\Throwable) {
            }
        }

        return $dump;
    }

    private function register(string $email): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, 'Alice', 'S3cret-password!');
    }

    private function tokenOf(Developer $developer): string
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $reloaded = $entityManager->find(Developer::class, $developer->getId());
        self::assertNotNull($reloaded);

        /** @var McpTokenManager $tokens */
        $tokens = static::getContainer()->get(McpTokenManager::class);

        return $tokens->reveal($reloaded);
    }
}
