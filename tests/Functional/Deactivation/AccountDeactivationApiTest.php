<?php

namespace App\Tests\Functional\Deactivation;

use App\Entity\Developer;
use App\Service\Developer\AccountActivation;
use App\Service\Developer\AvatarStorage;
use App\Service\Developer\DeveloperRegistration;
use App\Tests\Functional\VersionedAvatarUrlTrait;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use App\Tests\Integration\PasswordReset\PasswordResetRawRow;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Mime\Email;

/**
 * TASK 017: account deactivation / reactivation through the API.
 *
 * Contract (all routes authenticated, JSON 401 otherwise):
 * - POST /api/developers/{id}/deactivate and POST /api/developers/{id}/reactivate:
 *   200 {"id", "email", "name", "avatar", "active"} (avatar = URL or null, active = bool);
 *   404 {"error"} for an unknown id; idempotent (deactivating a deactivated account or
 *   reactivating an active one answers 200 with the current state).
 *   Deactivating oneself: 409 {"error"}, nothing changes (orchestrator decision).
 * - GET /api/developers: every developer, deactivated ones included (histories),
 *   ordered by name, each {"id", "email", "name", "avatar", "active"}.
 * - GET /api/developers/assignable: only active developers (candidates for new
 *   assignments), same shape and order.
 * - Deactivation invalidates the existing sessions immediately: the deactivated
 *   developer's next request gets 401 without any new login. After reactivation they
 *   can log in again.
 * - A password reset invalidates the developer's existing sessions too.
 * - The name and avatar of a deactivated developer stay visible (list, avatar route).
 *
 * Two "browsers" are simulated with one KernelBrowser by saving and restoring its cookie
 * jar (the session lives server side, in the mock file storage, across kernel reboots).
 * /api/login and /api/me keep their 4-key shape ({"id", "email", "name", "avatar"}, see
 * tests/Functional/Security/AuthenticationTest).
 */
final class AccountDeactivationApiTest extends WebTestCase
{
    use TestStorageDirectoryTrait;
    use VersionedAvatarUrlTrait;

    private const string PASSWORD = 'S3cret-password!';
    private const string NEW_PASSWORD = 'N3w-S3cret-password!';

    private KernelBrowser $client;

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    // ------------------------------------------------------------- deactivate / reactivate

    public function testDeveloperDeactivatesAnotherAccount(): void
    {
        $alice = $this->register('alice@example.com', 'Alice', 'avatars/alice.png');
        $this->register('bob@example.com', 'Bob');
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/developers/'.$alice->getId().'/deactivate');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([
            'id' => $alice->getId(),
            'email' => 'alice@example.com',
            'name' => 'Alice',
            'avatar' => self::assertVersionedAvatarUrl($alice->getId(), $this->responseJson()['avatar'] ?? null),
            'active' => false,
        ], $this->responseJson());
        self::assertFalse($this->findDeveloper($alice->getId())->isActive());
    }

    public function testDeveloperReactivatesADeactivatedAccount(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $this->deactivateDirectly($alice->getId());
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/developers/'.$alice->getId().'/reactivate');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([
            'id' => $alice->getId(),
            'email' => 'alice@example.com',
            'name' => 'Alice',
            'avatar' => null,
            'active' => true,
        ], $this->responseJson());
        self::assertTrue($this->findDeveloper($alice->getId())->isActive());
    }

    public function testDeactivatingAnAlreadyDeactivatedAccountIsIdempotent(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/developers/'.$alice->getId().'/deactivate');
        self::assertResponseStatusCodeSame(200);
        $this->client->request('POST', '/api/developers/'.$alice->getId().'/deactivate');

        self::assertResponseStatusCodeSame(200);
        self::assertFalse($this->responseJson()['active']);
        self::assertFalse($this->findDeveloper($alice->getId())->isActive());
    }

    public function testReactivatingAnActiveAccountIsIdempotent(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/developers/'.$alice->getId().'/reactivate');

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($this->responseJson()['active']);
        self::assertTrue($this->findDeveloper($alice->getId())->isActive());
    }

    public function testDeveloperCannotDeactivateThemselves(): void
    {
        $bob = $this->register('bob@example.com', 'Bob');
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/developers/'.$bob->getId().'/deactivate');

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertIsString($this->responseJson()['error'] ?? null);
        self::assertTrue($this->findDeveloper($bob->getId())->isActive());

        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function actions(): iterable
    {
        yield 'deactivate' => ['deactivate'];
        yield 'reactivate' => ['reactivate'];
    }

    #[DataProvider('actions')]
    public function testUnknownDeveloperIsNotFound(string $action): void
    {
        $bob = $this->register('bob@example.com', 'Bob');
        $this->loginAs('bob@example.com');

        $this->client->request('POST', '/api/developers/'.($bob->getId() + 1000).'/'.$action);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertIsString($this->responseJson()['error'] ?? null);
    }

    #[DataProvider('actions')]
    public function testAnonymousCannotChangeAnAccountState(string $action): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        if ('reactivate' === $action) {
            $this->deactivateDirectly($alice->getId());
        }

        $this->client->request('POST', '/api/developers/'.$alice->getId().'/'.$action);

        $this->assertUnauthorizedJson();
        self::assertSame('reactivate' !== $action, $this->findDeveloper($alice->getId())->isActive());
    }

    // ------------------------------------------------------------------------ sessions

    public function testDeactivationEndsTheExistingSessionsImmediately(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');

        $this->loginAs('alice@example.com');
        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(200);
        $aliceBrowser = $this->client->getCookieJar()->all();

        $bobBrowser = $this->loginAs('bob@example.com');
        $this->client->request('POST', '/api/developers/'.$alice->getId().'/deactivate');
        self::assertResponseStatusCodeSame(200);

        $this->useBrowser($aliceBrowser);
        $this->client->request('GET', '/api/me');
        $this->assertUnauthorizedJson();

        // The actor's own session is untouched.
        $this->useBrowser($bobBrowser);
        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(200);
    }

    public function testReactivatedDeveloperCanLogInAgain(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');

        $bobBrowser = $this->loginAs('bob@example.com');
        $this->client->request('POST', '/api/developers/'.$alice->getId().'/deactivate');
        self::assertResponseStatusCodeSame(200);

        $this->login('alice@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(401);

        $this->useBrowser($bobBrowser);
        $this->client->request('POST', '/api/developers/'.$alice->getId().'/reactivate');
        self::assertResponseStatusCodeSame(200);

        $this->loginAs('alice@example.com');
        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(200);
        self::assertSame($alice->getId(), $this->responseJson()['id']);
    }

    /**
     * TASK 191: a session opened before a deactivation stays dead after the reactivation,
     * even when it made no request while the account was deactivated.
     */
    public function testReactivationDoesNotRestoreTheSessionsOpenedBeforeTheDeactivation(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->register('bob@example.com', 'Bob');

        $aliceBrowser = $this->loginAs('alice@example.com');
        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(200);

        $bobBrowser = $this->loginAs('bob@example.com');
        $this->client->request('POST', '/api/developers/'.$alice->getId().'/deactivate');
        self::assertResponseStatusCodeSame(200);
        $this->client->request('POST', '/api/developers/'.$alice->getId().'/reactivate');
        self::assertResponseStatusCodeSame(200);

        $this->useBrowser($aliceBrowser);
        $this->client->request('GET', '/api/me');
        $this->assertUnauthorizedJson();

        // The actor's own session is untouched, and Alice can log in again.
        $this->useBrowser($bobBrowser);
        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(200);
        $this->loginAs('alice@example.com');
        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(200);
        self::assertSame($alice->getId(), $this->responseJson()['id']);
    }

    /**
     * TASK 191: same as above, the deactivation and reactivation going through the
     * service (MCP or any other caller) instead of the API.
     */
    public function testReactivationThroughTheServiceDoesNotRestoreTheSessions(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');

        $aliceBrowser = $this->loginAs('alice@example.com');

        /** @var AccountActivation $activation */
        $activation = static::getContainer()->get(AccountActivation::class);
        $activation->deactivate($this->findDeveloper($alice->getId()), $this->findDeveloper($bob->getId()));
        $activation->reactivate($this->findDeveloper($alice->getId()), $this->findDeveloper($bob->getId()));
        $this->entityManager()->clear();

        $this->useBrowser($aliceBrowser);
        $this->client->request('GET', '/api/me');
        $this->assertUnauthorizedJson();
    }

    public function testPasswordResetEndsTheExistingSessions(): void
    {
        $this->register('alice@example.com', 'Alice');
        $aliceBrowser = $this->loginAs('alice@example.com');

        // Sanity check of the two-browsers simulation: an empty jar is anonymous, and
        // restoring Alice's cookies resumes her session.
        $this->useBrowser([]);
        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(401);
        $this->useBrowser($aliceBrowser);
        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(200);

        // Somebody (another browser, anonymous) resets Alice's password.
        $this->useBrowser([]);
        $this->client->jsonRequest('POST', '/api/password-resets', ['email' => 'alice@example.com']);
        self::assertResponseStatusCodeSame(202);
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        $token = PasswordResetRawRow::tokenFrom($message);
        $this->client->jsonRequest('POST', '/api/password-resets/'.$token, ['password' => self::NEW_PASSWORD]);
        self::assertResponseStatusCodeSame(204);

        $this->useBrowser($aliceBrowser);
        $this->client->request('GET', '/api/me');
        $this->assertUnauthorizedJson();

        $this->login('alice@example.com', self::NEW_PASSWORD);
        self::assertResponseStatusCodeSame(200);
        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(200);
    }

    // ------------------------------------------------------------------- developer lists

    public function testListContainsEveryDeveloperOrderedByNameIncludingDeactivatedOnes(): void
    {
        $carol = $this->register('carol@example.com', 'Carol', $this->storeAvatar());
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $this->deactivateDirectly($carol->getId());
        $this->loginAs('bob@example.com');

        $this->client->request('GET', '/api/developers');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([
            ['id' => $alice->getId(), 'email' => 'alice@example.com', 'name' => 'Alice', 'avatar' => null, 'active' => true],
            ['id' => $bob->getId(), 'email' => 'bob@example.com', 'name' => 'Bob', 'avatar' => null, 'active' => true],
            ['id' => $carol->getId(), 'email' => 'carol@example.com', 'name' => 'Carol', 'avatar' => self::assertVersionedAvatarUrl($carol->getId(), $this->responseJson()[2]['avatar'] ?? null), 'active' => false],
        ], $this->responseJson());
    }

    public function testAssignableListContainsOnlyActiveDevelopers(): void
    {
        $carol = $this->register('carol@example.com', 'Carol');
        $alice = $this->register('alice@example.com', 'Alice');
        $bob = $this->register('bob@example.com', 'Bob');
        $this->deactivateDirectly($alice->getId());
        $this->loginAs('bob@example.com');

        $this->client->request('GET', '/api/developers/assignable');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([
            ['id' => $bob->getId(), 'email' => 'bob@example.com', 'name' => 'Bob', 'avatar' => null, 'active' => true],
            ['id' => $carol->getId(), 'email' => 'carol@example.com', 'name' => 'Carol', 'avatar' => null, 'active' => true],
        ], $this->responseJson());

        $this->client->request('POST', '/api/developers/'.$alice->getId().'/reactivate');
        self::assertResponseStatusCodeSame(200);

        $this->client->request('GET', '/api/developers/assignable');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            [$alice->getId(), $bob->getId(), $carol->getId()],
            array_column($this->responseJson(), 'id'),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function listPaths(): iterable
    {
        yield 'all' => ['/api/developers'];
        yield 'assignable' => ['/api/developers/assignable'];
    }

    #[DataProvider('listPaths')]
    public function testListsRequireAuthentication(string $path): void
    {
        $this->register('alice@example.com', 'Alice');

        $this->client->request('GET', $path);

        $this->assertUnauthorizedJson();
    }

    public function testAvatarOfADeactivatedDeveloperIsStillServed(): void
    {
        $carol = $this->register('carol@example.com', 'Carol', $this->storeAvatar());
        $this->register('bob@example.com', 'Bob');
        $this->loginAs('bob@example.com');
        $this->client->request('POST', '/api/developers/'.$carol->getId().'/deactivate');
        self::assertResponseStatusCodeSame(200);

        $this->client->request('GET', '/api/developers/'.$carol->getId().'/avatar');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::png(), $this->client->getInternalResponse()->getContent());
    }

    // ---------------------------------------------------------------------- helpers

    private function register(string $email, string $name, ?string $avatar = null): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, self::PASSWORD, $avatar);
    }

    /**
     * Deactivates directly in the database (test setup, independent of the API).
     */
    private function deactivateDirectly(?int $id): void
    {
        $developer = $this->findDeveloper($id);
        $developer->deactivate();
        $this->entityManager()->flush();
        $this->entityManager()->clear();
    }

    /**
     * Logs in with a fresh browser (empty cookie jar) and returns its cookies, which can
     * be restored later with useBrowser() to act again as that browser.
     *
     * @return list<Cookie>
     */
    private function loginAs(string $email): array
    {
        $this->login($email, self::PASSWORD);
        self::assertResponseStatusCodeSame(200);

        return array_values($this->client->getCookieJar()->all());
    }

    private function login(string $email, string $password): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => $password]);
    }

    /**
     * @param list<Cookie> $cookies
     */
    private function useBrowser(array $cookies): void
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();
        foreach ($cookies as $cookie) {
            $jar->set($cookie);
        }
    }

    private function storeAvatar(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-avatar-');
        self::assertNotFalse($path);
        file_put_contents($path, self::png());
        $this->temporaryFiles[] = $path;

        /** @var AvatarStorage $storage */
        $storage = static::getContainer()->get(AvatarStorage::class);

        return $storage->store(new \SplFileInfo($path));
    }

    /** A valid 1x1 PNG. */
    private static function png(): string
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==', true);
        if (false === $png) {
            throw new \LogicException('The PNG fixture is not valid base64.');
        }

        return $png;
    }

    private function assertUnauthorizedJson(): void
    {
        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
    }

    private function findDeveloper(?int $id): Developer
    {
        $this->entityManager()->clear();
        $developer = $this->entityManager()->find(Developer::class, $id);
        self::assertNotNull($developer);

        return $developer;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return array<mixed>
     */
    private function responseJson(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
