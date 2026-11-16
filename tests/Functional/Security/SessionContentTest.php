<?php

namespace App\Tests\Functional\Security;

use App\Entity\Developer;
use App\Entity\Team;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use App\Service\Team\TeamManagement;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * TASK 173: the developer written to the session storage is reduced to what the session
 * needs (id, email, active state and a crc32c of the password hash): no password hash,
 * no MCP token (hash or encrypted), no selected team entity.
 *
 * The session still works, and a password change or a deactivation still ends it
 * (see also tests/Functional/Deactivation/AccountDeactivationApiTest).
 */
final class SessionContentTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testSessionStorageHoldsNeitherThePasswordHashNorTheMcpToken(): void
    {
        $alice = $this->register('alice@example.com');
        $team = $this->createTeam('Core team');
        $alice = $this->reload($alice);
        $alice->selectTeam($this->entityManager()->find(Team::class, $team->getId()));
        $this->entityManager()->flush();
        $alice = $this->reload($alice);
        $passwordHash = (string) $alice->getPassword();
        $mcpTokenHash = (string) $alice->getMcpTokenHash();
        $mcpTokenEncrypted = (string) $alice->getMcpTokenEncrypted();
        /** @var McpTokenManager $tokens */
        $tokens = static::getContainer()->get(McpTokenManager::class);
        $mcpToken = $tokens->reveal($alice);
        self::assertNotSame('', $passwordHash);
        self::assertNotSame('', $mcpTokenHash);
        self::assertNotSame('', $mcpTokenEncrypted);

        $this->login('alice@example.com');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/api/me');
        self::assertResponseIsSuccessful();

        $session = $this->sessionStorageContent();
        self::assertStringContainsString('alice@example.com', $session, 'Sanity check: the session file holds the security token.');
        self::assertStringNotContainsString($passwordHash, $session);
        self::assertStringNotContainsString($mcpTokenHash, $session);
        self::assertStringNotContainsString($mcpTokenEncrypted, $session);
        self::assertStringNotContainsString($mcpToken, $session);
        self::assertStringNotContainsString('mcpToken', $session);
        self::assertStringNotContainsString('selectedTeam', $session);
        self::assertStringNotContainsString('Core team', $session);
    }

    public function testSessionStillAuthenticatesTheFollowingRequests(): void
    {
        $this->register('alice@example.com');
        $this->login('alice@example.com');
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/api/me');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/api/me');

        self::assertResponseIsSuccessful();
        $me = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($me);
        self::assertSame('alice@example.com', $me['email']);
    }

    public function testPasswordChangeStillEndsTheSession(): void
    {
        $alice = $this->register('alice@example.com');
        $this->login('alice@example.com');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/api/me');
        self::assertResponseIsSuccessful();

        $alice = $this->reload($alice);
        $alice->setPassword(password_hash('An0ther-password!', \PASSWORD_BCRYPT, ['cost' => 4]));
        $this->entityManager()->flush();

        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testDeactivationStillEndsTheSession(): void
    {
        $alice = $this->register('alice@example.com');
        $this->login('alice@example.com');
        self::assertResponseIsSuccessful();

        $alice = $this->reload($alice);
        $alice->deactivate();
        $this->entityManager()->flush();

        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(401);
    }

    /**
     * Raw content of the session storage of the client (mock file storage of the test env).
     */
    private function sessionStorageContent(): string
    {
        $sessionId = null;
        foreach ($this->client->getCookieJar()->all() as $cookie) {
            if (str_contains(strtoupper($cookie->getName()), 'SESS')) {
                $sessionId = $cookie->getValue();
            }
        }
        self::assertNotNull($sessionId, 'The login must set a session cookie.');

        $directory = static::getContainer()->getParameter('kernel.cache_dir').'/sessions';
        $files = glob($directory.'/'.$sessionId.'*') ?: [];
        self::assertCount(1, $files, 'The session file of the client must exist in '.$directory);

        return (string) file_get_contents($files[0]);
    }

    private function register(string $email): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, 'Alice', self::PASSWORD);
    }

    private function createTeam(string $name): Team
    {
        /** @var TeamManagement $teams */
        $teams = static::getContainer()->get(TeamManagement::class);

        return $teams->create($name);
    }

    private function login(string $email): void
    {
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => self::PASSWORD]);
    }

    private function reload(Developer $developer): Developer
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();
        $reloaded = $entityManager->find(Developer::class, $developer->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
