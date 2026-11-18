<?php

namespace App\Tests\Functional\Mcp;

use App\Entity\Developer;
use App\Service\Developer\AccountActivation;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 059 / 060: the MCP endpoint (POST /mcp, Streamable HTTP of symfony/mcp-bundle).
 *
 * - Every request carries the personal MCP token of a developer: "Authorization: Bearer <token>".
 * - A missing, unknown, replaced (previous token) or deactivated developer's token is refused
 *   with a JSON 401 before any MCP method runs.
 * - A deactivated account loses MCP access immediately; reactivation restores it with the same token.
 * - The endpoint does not use the PHP session (stateless firewall): no session cookie is set.
 */
final class McpEndpointTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testRequestWithoutAuthorizationHeaderIsRefused(): void
    {
        $this->postInitialize();

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['error' => 'Authentication required.'], $this->responseJson());
    }

    /** TASK 200 (point 4): every method needs the token, OPTIONS (CORS preflight) included. */
    public function testOptionsWithoutAuthorizationHeaderIsRefused(): void
    {
        $this->client->request('OPTIONS', '/mcp');

        self::assertResponseStatusCodeSame(401);
        self::assertSame(['error' => 'Authentication required.'], $this->responseJson());
    }

    public function testNonBearerAuthorizationIsRefused(): void
    {
        $this->postInitialize(['HTTP_AUTHORIZATION' => 'Basic '.base64_encode('alice@example.com:'.self::PASSWORD)]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testUnknownTokenIsRefused(): void
    {
        $this->register('alice@example.com', 'Alice');

        $this->postInitialize(['HTTP_AUTHORIZATION' => 'Bearer not-a-real-token']);

        self::assertResponseStatusCodeSame(401);
        self::assertArrayHasKey('error', $this->responseJson());
    }

    public function testEmptyBearerTokenIsRefused(): void
    {
        $this->register('alice@example.com', 'Alice');

        $this->postInitialize(['HTTP_AUTHORIZATION' => 'Bearer ']);

        self::assertResponseStatusCodeSame(401);
    }

    public function testValidTokenInitializesTheServer(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');

        $this->postInitialize(['HTTP_AUTHORIZATION' => 'Bearer '.$this->tokenOf($alice)]);

        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression('/"serverInfo"/', (string) $this->client->getResponse()->getContent());
        self::assertMatchesRegularExpression('/"name"\s*:\s*"kanbai"/', (string) $this->client->getResponse()->getContent());
    }

    public function testAuthenticatedRequestSetsNoSessionCookie(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');

        $this->postInitialize(['HTTP_AUTHORIZATION' => 'Bearer '.$this->tokenOf($alice)]);

        self::assertResponseIsSuccessful();
        $sessionCookies = array_filter(
            $this->client->getResponse()->headers->getCookies(),
            static fn ($cookie): bool => 'PHPSESSID' === $cookie->getName(),
        );
        self::assertSame([], $sessionCookies);
    }

    public function testReplacedTokenIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $previous = $this->tokenOf($alice);

        /** @var McpTokenManager $tokens */
        $tokens = static::getContainer()->get(McpTokenManager::class);
        // Reload the developer: tokenOf() cleared the EntityManager, so $alice is detached.
        $tokens->assignNewToken($this->findDeveloper($alice->getId()));
        $this->entityManager()->flush();

        $this->postInitialize(['HTTP_AUTHORIZATION' => 'Bearer '.$previous]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testDeactivatedDeveloperLosesMcpAccessImmediately(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $token = $this->tokenOf($alice);

        $this->postInitialize(['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseIsSuccessful();

        /** @var AccountActivation $activation */
        $activation = static::getContainer()->get(AccountActivation::class);
        $activation->deactivate($this->findDeveloper($alice->getId()), $this->findDeveloper($bob->getId()));
        $this->entityManager()->flush();

        $this->postInitialize(['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testReactivatedDeveloperRegainsMcpAccessWithTheSameToken(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $token = $this->tokenOf($alice);

        /** @var AccountActivation $activation */
        $activation = static::getContainer()->get(AccountActivation::class);
        $activation->deactivate($this->findDeveloper($alice->getId()), $this->findDeveloper($bob->getId()));
        $activation->reactivate($this->findDeveloper($alice->getId()), $this->findDeveloper($bob->getId()));
        $this->entityManager()->flush();

        $this->postInitialize(['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseIsSuccessful();
    }

    public function testServerIdentifiesTheDeveloperOwningTheToken(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');

        $this->postInitialize(['HTTP_AUTHORIZATION' => 'Bearer '.$this->tokenOf($alice)]);

        self::assertResponseIsSuccessful();
        $identified = $this->authenticatedDeveloper();
        self::assertNotNull($identified);
        self::assertSame($alice->getId(), $identified->getId());
        self::assertSame('alice@example.com', $identified->getUserIdentifier());
    }

    public function testClientCannotChangeTheIdentityOfTheDeveloper(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');

        $this->postInitialize([
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokenOf($alice),
            'HTTP_X_DEVELOPER_ID' => (string) $bob->getId(),
            'HTTP_X_USER_EMAIL' => 'bob@example.com',
        ]);

        self::assertResponseIsSuccessful();
        $identified = $this->authenticatedDeveloper();
        self::assertNotNull($identified);
        self::assertSame($alice->getId(), $identified->getId());
    }

    public function testTokenInTheUrlIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');

        $this->postInitialize([], '/mcp?token='.$this->tokenOf($alice));

        self::assertResponseStatusCodeSame(401);
        self::assertNull($this->authenticatedDeveloper());
    }

    public function testTokenInAnotherHeaderIsRefused(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');

        $this->postInitialize(['HTTP_X_MCP_TOKEN' => $this->tokenOf($alice)]);

        self::assertResponseStatusCodeSame(401);
        self::assertNull($this->authenticatedDeveloper());
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @param array<string, string> $server
     */
    private function postInitialize(array $server = [], string $uri = '/mcp'): void
    {
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'kanbai-test', 'version' => '1.0.0'],
            ],
        ], \JSON_THROW_ON_ERROR);

        $this->client->request(
            'POST',
            $uri,
            [],
            [],
            $server + [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json, text/event-stream',
            ],
            $body,
        );
    }

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, self::PASSWORD);
    }

    private function tokenOf(Developer $developer): string
    {
        /** @var McpTokenManager $tokens */
        $tokens = static::getContainer()->get(McpTokenManager::class);

        return $tokens->reveal($this->findDeveloper($developer->getId()));
    }

    /**
     * The developer the firewall authenticated for the last request, or null.
     */
    private function authenticatedDeveloper(): ?Developer
    {
        $user = static::getContainer()->get('security.token_storage')->getToken()?->getUser();

        return $user instanceof Developer ? $user : null;
    }

    private function findDeveloper(?int $id): Developer
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();

        $developer = $entityManager->find(Developer::class, $id);
        self::assertNotNull($developer);

        return $developer;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function responseJson(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);

        return $decoded;
    }
}
