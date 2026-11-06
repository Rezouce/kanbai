<?php

namespace App\Tests\Functional\Security;

use App\Entity\Developer;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use App\Tests\Functional\VersionedAvatarUrlTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserCookie;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Session-based authentication of the JSON API (json_login on POST /api/login).
 */
final class AuthenticationTest extends WebTestCase
{
    use VersionedAvatarUrlTrait;

    private const PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testActiveDeveloperLogsInAndGetsTheirProfile(): void
    {
        $developer = $this->registerDeveloper('alice@example.com', 'Alice', 'avatars/alice.png');

        $this->login('alice@example.com', self::PASSWORD);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([
            'id' => $developer->getId(),
            'email' => 'alice@example.com',
            'name' => 'Alice',
            'avatar' => self::assertVersionedAvatarUrl($developer->getId(), $this->responseJson()['avatar'] ?? null),
        ], $this->responseJson());
    }

    public function testLoginResponseHasANullAvatarWhenNoneIsSet(): void
    {
        $developer = $this->registerDeveloper('alice@example.com', 'Alice');

        $this->login('alice@example.com', self::PASSWORD);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            'id' => $developer->getId(),
            'email' => 'alice@example.com',
            'name' => 'Alice',
            'avatar' => null,
        ], $this->responseJson());
    }

    public function testSessionKeepsTheDeveloperAuthenticatedOnSubsequentRequests(): void
    {
        $developer = $this->registerDeveloper('alice@example.com', 'Alice');

        $this->login('alice@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(200);

        $this->client->request('GET', '/api/me');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([
            'id' => $developer->getId(),
            'email' => 'alice@example.com',
            'name' => 'Alice',
            'avatar' => null,
        ], $this->responseJson());
    }

    public function testEmailIsMatchedCaseInsensitivelyAndTrimmed(): void
    {
        $developer = $this->registerDeveloper('alice@example.com', 'Alice');

        $this->login(' ALICE@Example.com ', self::PASSWORD);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($developer->getId(), $this->responseJson()['id']);
        self::assertSame('alice@example.com', $this->responseJson()['email']);
    }

    public function testWrongPasswordIsRefused(): void
    {
        $this->registerDeveloper('alice@example.com', 'Alice');

        $this->login('alice@example.com', 'wrong-password');

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());

        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testUnknownEmailIsRefusedWithTheSameBodyAsAWrongPassword(): void
    {
        $this->registerDeveloper('alice@example.com', 'Alice');

        $this->login('alice@example.com', 'wrong-password');
        self::assertResponseStatusCodeSame(401);
        $wrongPasswordBody = $this->responseJson();

        $this->login('nobody@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        self::assertSame($wrongPasswordBody, $this->responseJson());
    }

    public function testDeactivatedDeveloperCannotLogInEvenWithTheRightPassword(): void
    {
        $developer = $this->registerDeveloper('alice@example.com', 'Alice');
        $developer->deactivate();
        $this->entityManager()->flush();

        $this->login('alice@example.com', self::PASSWORD);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $body = $this->responseJson();
        self::assertArrayHasKey('error', $body);
        self::assertIsString($body['error']);

        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(401);
    }

    /**
     * Decision: with the correct password, a deactivated account gets a specific
     * message (the password already proved ownership, so revealing the state leaks
     * nothing), distinct from the generic invalid-credentials message.
     */
    public function testDeactivatedAccountMessageDiffersFromInvalidCredentialsMessage(): void
    {
        $developer = $this->registerDeveloper('alice@example.com', 'Alice');

        $this->login('alice@example.com', 'wrong-password');
        self::assertResponseStatusCodeSame(401);
        $invalidCredentials = $this->responseJson()['error'];

        $developer->deactivate();
        $this->entityManager()->flush();

        $this->login('alice@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(401);

        self::assertNotSame($invalidCredentials, $this->responseJson()['error']);
    }

    public function testDeactivatedDeveloperWithAWrongPasswordGetsTheGenericMessage(): void
    {
        $this->registerDeveloper('bob@example.com', 'Bob');
        $this->login('bob@example.com', 'wrong-password');
        self::assertResponseStatusCodeSame(401);
        $invalidCredentials = $this->responseJson();

        $developer = $this->registerDeveloper('alice@example.com', 'Alice');
        $developer->deactivate();
        $this->entityManager()->flush();

        $this->login('alice@example.com', 'wrong-password');

        self::assertResponseStatusCodeSame(401);
        self::assertSame($invalidCredentials, $this->responseJson());
    }

    public function testMeIsUnauthorizedJsonWhenNotAuthenticated(): void
    {
        $this->client->request('GET', '/api/me');

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertFalse($this->client->getResponse()->headers->has('Location'));
        self::assertArrayHasKey('error', $this->responseJson());
    }

    public function testLogoutEndsTheSession(): void
    {
        $this->registerDeveloper('alice@example.com', 'Alice');
        $this->login('alice@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(200);

        $this->client->request('POST', '/api/logout');

        self::assertResponseStatusCodeSame(204);
        self::assertFalse($this->client->getResponse()->headers->has('Location'));

        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testResponsesNeverExposeThePasswordHashOrTheMcpToken(): void
    {
        $developer = $this->registerDeveloper('alice@example.com', 'Alice');
        $hash = (string) $developer->getPassword();
        $token = $this->mcpTokens()->reveal($developer);
        $tokenHash = (string) $developer->getMcpTokenHash();
        $tokenEncrypted = (string) $developer->getMcpTokenEncrypted();

        $this->login('alice@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(200);
        $loginContent = (string) $this->client->getResponse()->getContent();

        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(200);
        $meContent = (string) $this->client->getResponse()->getContent();

        foreach ([$loginContent, $meContent] as $content) {
            $decoded = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(['id', 'email', 'name', 'avatar'], array_keys($decoded));
            foreach ([$hash, $token, $tokenHash, $tokenEncrypted] as $secret) {
                self::assertStringNotContainsString($secret, $content);
                self::assertStringNotContainsString(json_encode($secret, \JSON_THROW_ON_ERROR), $content);
            }
        }
    }

    public function testPasswordIsStoredHashedWithAnAdaptiveAlgorithm(): void
    {
        $developer = $this->registerDeveloper('alice@example.com', 'Alice');
        $this->entityManager()->clear();

        $reloaded = $this->entityManager()->find(Developer::class, $developer->getId());
        self::assertNotNull($reloaded);
        $hash = (string) $reloaded->getPassword();

        self::assertNotSame(self::PASSWORD, $hash);
        self::assertStringNotContainsString(self::PASSWORD, $hash);
        self::assertMatchesRegularExpression('/^(\$2y\$|\$argon2id?\$)/', $hash);
        self::assertTrue(password_verify(self::PASSWORD, $hash));
        self::assertFalse(password_verify('wrong-password', $hash));
    }

    public function testSessionCookieIsHttpOnlyAndSameSite(): void
    {
        $this->registerDeveloper('alice@example.com', 'Alice');

        $this->login('alice@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(200);

        $cookie = $this->sessionCookieFromResponse();
        self::assertNotNull($cookie, 'Login must set the session cookie.');
        self::assertTrue($cookie->isHttpOnly());
        self::assertContains($cookie->getSameSite(), [Cookie::SAMESITE_LAX, Cookie::SAMESITE_STRICT]);
    }

    public function testSessionIdChangesOnLogin(): void
    {
        $this->registerDeveloper('alice@example.com', 'Alice');

        // First login only to learn the session cookie name.
        $this->login('alice@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(200);
        $sessionName = $this->sessionName();

        // An attacker-planted session id must not survive authentication.
        $planted = 'plantedsessionid0123456789abcdef';
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set(new BrowserCookie($sessionName, $planted));

        $this->login('alice@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(200);

        $cookie = $this->sessionCookieFromResponse();
        self::assertNotNull($cookie, 'Login must issue a new session cookie.');
        self::assertNotSame($planted, $cookie->getValue());
        self::assertNotSame($planted, $this->client->getCookieJar()->get($sessionName)?->getValue());

        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(200);
    }

    private function registerDeveloper(string $email, string $name, ?string $avatar = null): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, self::PASSWORD, $avatar);
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function mcpTokens(): McpTokenManager
    {
        return static::getContainer()->get(McpTokenManager::class);
    }

    private function login(string $email, string $password): void
    {
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => $password]);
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

    private function sessionName(): string
    {
        return $this->client->getRequest()->getSession()->getName();
    }

    private function sessionCookieFromResponse(): ?Cookie
    {
        $name = $this->sessionName();
        foreach ($this->client->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name && '' !== (string) $cookie->getValue() && !$cookie->isCleared()) {
                return $cookie;
            }
        }

        return null;
    }
}
