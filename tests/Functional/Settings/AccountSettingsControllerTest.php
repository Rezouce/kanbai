<?php

namespace App\Tests\Functional\Settings;

use App\Entity\Developer;
use App\Service\Developer\AvatarStorage;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use App\Tests\Functional\VersionedAvatarUrlTrait;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * TASK 016: account settings of the authenticated developer.
 *
 * - PATCH /api/me (JSON {"name"}): 200 + DeveloperView {"id", "email", "name", "avatar"}
 *   with the trimmed new name; 422 for a blank name (nothing changed). Any other field
 *   ("email", "password", "mcpToken", "active", "id") is ignored.
 * - POST /api/me/avatar (multipart, file field "avatar"): 200 + DeveloperView; the avatar
 *   is replaced, its URL is "/api/developers/{id}/avatar?v=<version>" with a new version
 *   (cache-buster, TASK 081), the old file is deleted from the storage; 422 for a
 *   non-image (previous avatar kept). Renaming keeps the avatar URL.
 * - GET /api/developers/{id}/avatar: "Cache-Control" with no-cache (or no-store) and an
 *   ETag that changes when the avatar is replaced, so every view shows the new one.
 * - GET /api/me/settings: 200 {"id", "email", "name", "avatar", "mcpToken"}, the clear
 *   MCP token being displayed read-only. The token never appears in /api/me nor /api/login.
 * - Email and MCP token are read-only: no endpoint changes them.
 * - All of these require authentication (JSON 401 otherwise).
 */
final class AccountSettingsControllerTest extends WebTestCase
{
    use TestStorageDirectoryTrait;
    use VersionedAvatarUrlTrait;

    private const string PASSWORD = 'S3cret-password!';

    /** 1x1 transparent PNG. */
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82";

    /** An SVG image carrying a script. */
    private const string SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><script>alert(document.cookie)</script></svg>';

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

    // ---------------------------------------------------------------- PATCH /api/me

    public function testDeveloperChangesTheirName(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->login('alice@example.com', self::PASSWORD);

        $this->client->jsonRequest('PATCH', '/api/me', ['name' => '  Alice Martin  ']);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([
            'id' => $alice->getId(),
            'email' => 'alice@example.com',
            'name' => 'Alice Martin',
            'avatar' => null,
        ], $this->responseJson());

        self::assertSame('Alice Martin', $this->findDeveloper($alice->getId())->getName());

        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(200);
        self::assertSame('Alice Martin', $this->responseJson()['name']);
    }

    public function testNameChangeKeepsTheAvatarUrl(): void
    {
        $alice = $this->register('alice@example.com', 'Alice', $this->storeAvatar(self::PNG));
        $this->login('alice@example.com', self::PASSWORD);
        $avatarUrl = self::assertVersionedAvatarUrl($alice->getId(), $this->responseJson()['avatar']);

        $this->client->jsonRequest('PATCH', '/api/me', ['name' => 'Alice Martin']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($avatarUrl, $this->responseJson()['avatar']);
    }

    #[DataProvider('blankNames')]
    public function testBlankNameIsRejected(string $name): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->login('alice@example.com', self::PASSWORD);

        $this->client->jsonRequest('PATCH', '/api/me', ['name' => $name]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Alice', $this->findDeveloper($alice->getId())->getName());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blankNames(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => ['   '];
    }

    public function testReadOnlyFieldsSentWithTheNameAreIgnored(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $tokenHash = $alice->getMcpTokenHash();
        $token = $this->mcpTokens()->reveal($alice);
        $this->login('alice@example.com', self::PASSWORD);

        $this->client->jsonRequest('PATCH', '/api/me', [
            'name' => 'Alice Martin',
            'email' => 'intruder@example.com',
            'password' => 'N3w-password!',
            'mcpToken' => 'forged-token',
            'active' => false,
            'id' => $alice->getId() + 1000,
        ]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            'id' => $alice->getId(),
            'email' => 'alice@example.com',
            'name' => 'Alice Martin',
            'avatar' => null,
        ], $this->responseJson());

        $reloaded = $this->findDeveloper($alice->getId());
        self::assertSame('alice@example.com', $reloaded->getEmail());
        self::assertSame('Alice Martin', $reloaded->getName());
        self::assertTrue($reloaded->isActive());
        self::assertSame($tokenHash, $reloaded->getMcpTokenHash());
        self::assertSame($token, $this->mcpTokens()->reveal($reloaded));

        // Credentials unchanged: the old email/password pair still works, the sent ones do not.
        $this->client->request('POST', '/api/logout');
        $this->login('intruder@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(401);
        $this->login('alice@example.com', 'N3w-password!');
        self::assertResponseStatusCodeSame(401);
        $this->login('alice@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($alice->getId(), $this->responseJson()['id']);
    }

    public function testChangingTheNameRequiresAuthentication(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');

        $this->client->jsonRequest('PATCH', '/api/me', ['name' => 'Intruder']);

        $this->assertUnauthorizedJson();
        self::assertSame('Alice', $this->findDeveloper($alice->getId())->getName());
    }

    // ---------------------------------------------------------- POST /api/me/avatar

    public function testDeveloperUploadsAnAvatarWhenTheyHadNone(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->login('alice@example.com', self::PASSWORD);

        $this->uploadAvatar(self::PNG);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $avatarUrl = self::assertVersionedAvatarUrl($alice->getId(), $this->responseJson()['avatar'] ?? null);
        self::assertSame([
            'id' => $alice->getId(),
            'email' => 'alice@example.com',
            'name' => 'Alice',
            'avatar' => $avatarUrl,
        ], $this->responseJson());

        $this->client->request('GET', $avatarUrl);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::PNG, $this->client->getInternalResponse()->getContent());
    }

    public function testDeveloperReplacesTheirAvatarAndTheOldFileIsDeleted(): void
    {
        $oldReference = $this->storeAvatar(self::PNG);
        $alice = $this->register('alice@example.com', 'Alice', $oldReference);
        $oldPath = $this->avatarStorage()->path($oldReference);
        self::assertNotNull($oldPath);
        $this->login('alice@example.com', self::PASSWORD);
        $oldAvatarUrl = self::assertVersionedAvatarUrl($alice->getId(), $this->responseJson()['avatar']);

        $this->uploadAvatar(self::otherPng());

        self::assertResponseStatusCodeSame(200);
        $avatarUrl = self::assertVersionedAvatarUrl($alice->getId(), $this->responseJson()['avatar']);
        self::assertNotSame($oldAvatarUrl, $avatarUrl);

        $newReference = $this->findDeveloper($alice->getId())->getAvatar();
        self::assertNotNull($newReference);
        self::assertNotSame($oldReference, $newReference);
        self::assertFileDoesNotExist($oldPath);
        self::assertNull($this->avatarStorage()->path($oldReference));
        self::assertNotNull($this->avatarStorage()->path($newReference));

        $this->client->request('GET', $avatarUrl);
        self::assertResponseStatusCodeSame(200);
        self::assertStringStartsWith('image/png', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame(self::otherPng(), $this->client->getInternalResponse()->getContent());

        $this->client->request('GET', '/api/me');
        self::assertSame($avatarUrl, $this->responseJson()['avatar']);
    }

    public function testNonImageAvatarIsRejectedAndThePreviousOneIsKept(): void
    {
        $reference = $this->storeAvatar(self::PNG);
        $alice = $this->register('alice@example.com', 'Alice', $reference);
        $this->login('alice@example.com', self::PASSWORD);

        $this->uploadAvatar("This is not an image.\n");

        self::assertResponseStatusCodeSame(422);
        self::assertSame($reference, $this->findDeveloper($alice->getId())->getAvatar());
        self::assertNotNull($this->avatarStorage()->path($reference));

        $this->client->request('GET', '/api/developers/'.$alice->getId().'/avatar');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::PNG, $this->client->getInternalResponse()->getContent());
    }

    /**
     * An SVG can carry scripts: served from the application origin it would run with the
     * viewer's session (stored XSS). Only raster formats are accepted as avatars.
     */
    public function testSvgAvatarIsRejectedAndThePreviousOneIsKept(): void
    {
        $reference = $this->storeAvatar(self::PNG);
        $alice = $this->register('alice@example.com', 'Alice', $reference);
        $this->login('alice@example.com', self::PASSWORD);

        $this->uploadAvatar(self::SVG);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($reference, $this->findDeveloper($alice->getId())->getAvatar());
        self::assertNotNull($this->avatarStorage()->path($reference));
    }

    public function testAvatarStorageRejectsSvg(): void
    {
        $this->expectException(ValidationFailedException::class);

        $this->storeAvatar(self::SVG);
    }

    /**
     * Whatever the stored content (e.g. an SVG stored before formats were restricted), the
     * avatar response forbids scripts and active content: it can only be displayed.
     */
    public function testAvatarIsServedWithAContentSecurityPolicyForbiddingScripts(): void
    {
        $reference = $this->storeAvatar(self::PNG);
        $alice = $this->register('alice@example.com', 'Alice', $reference);
        $path = $this->avatarStorage()->path($reference);
        self::assertNotNull($path);
        file_put_contents($path, self::SVG);
        $this->login('alice@example.com', self::PASSWORD);

        $this->client->request('GET', '/api/developers/'.$alice->getId().'/avatar');

        self::assertResponseStatusCodeSame(200);
        $policy = (string) $this->client->getResponse()->headers->get('Content-Security-Policy');
        self::assertStringContainsString("default-src 'none'", $policy);
        self::assertMatchesRegularExpression('/(^|;)\s*sandbox\s*(;|$)/', $policy);
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
    }

    public function testUploadingAnAvatarRequiresAuthentication(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');

        $this->uploadAvatar(self::PNG);

        $this->assertUnauthorizedJson();
        self::assertNull($this->findDeveloper($alice->getId())->getAvatar());
    }

    // ------------------------------------------------ avatar freshness everywhere

    public function testAvatarIsServedWithRevalidationAndAnEtagThatChangesOnReplacement(): void
    {
        $alice = $this->register('alice@example.com', 'Alice', $this->storeAvatar(self::PNG));
        $avatarUrl = '/api/developers/'.$alice->getId().'/avatar';
        $this->login('alice@example.com', self::PASSWORD);

        $this->client->request('GET', $avatarUrl);
        self::assertResponseStatusCodeSame(200);
        $this->assertRevalidatedEveryTime();
        $oldEtag = $this->client->getResponse()->headers->get('ETag');
        self::assertNotNull($oldEtag);
        self::assertNotSame('', $oldEtag);

        $this->uploadAvatar(self::otherPng());
        self::assertResponseStatusCodeSame(200);

        // A client revalidating with the old ETag gets the new image.
        $this->client->request('GET', $avatarUrl, server: ['HTTP_IF_NONE_MATCH' => $oldEtag]);
        self::assertResponseStatusCodeSame(200);
        $this->assertRevalidatedEveryTime();
        $newEtag = $this->client->getResponse()->headers->get('ETag');
        self::assertNotNull($newEtag);
        self::assertNotSame($oldEtag, $newEtag);
        self::assertSame(self::otherPng(), $this->client->getInternalResponse()->getContent());
    }

    /**
     * TASK 081: the avatar URL changes on every replacement (cache-buster) and stays stable
     * when the developer is renamed; other developers get the new image at the new URL.
     */
    public function testAvatarUrlChangesOnEachReplacementAndStaysStableOnRename(): void
    {
        $alice = $this->register('alice@example.com', 'Alice', $this->storeAvatar(self::PNG));
        $this->register('bob@example.com', 'Bob');

        $this->login('alice@example.com', self::PASSWORD);
        $initialUrl = self::assertVersionedAvatarUrl($alice->getId(), $this->responseJson()['avatar']);

        $this->uploadAvatar(self::otherPng());
        self::assertResponseStatusCodeSame(200);
        $firstReplacementUrl = self::assertVersionedAvatarUrl($alice->getId(), $this->responseJson()['avatar']);
        self::assertNotSame($initialUrl, $firstReplacementUrl);

        $this->client->jsonRequest('PATCH', '/api/me', ['name' => 'Alice Martin']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($firstReplacementUrl, $this->responseJson()['avatar']);

        $this->uploadAvatar(self::PNG);
        self::assertResponseStatusCodeSame(200);
        $avatarUrl = self::assertVersionedAvatarUrl($alice->getId(), $this->responseJson()['avatar']);
        self::assertNotSame($firstReplacementUrl, $avatarUrl);
        self::assertNotSame($initialUrl, $avatarUrl);

        $this->client->request('POST', '/api/logout');
        $this->login('bob@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(200);

        $this->client->request('GET', '/api/developers');
        self::assertResponseStatusCodeSame(200);
        $aliceRow = array_values(array_filter($this->responseJson(), static fn (mixed $row): bool => \is_array($row) && ($row['id'] ?? null) === $alice->getId()));
        self::assertSame($avatarUrl, $aliceRow[0]['avatar'] ?? null);

        $this->client->request('GET', $avatarUrl);

        self::assertResponseStatusCodeSame(200);
        $this->assertRevalidatedEveryTime();
        self::assertSame(self::PNG, $this->client->getInternalResponse()->getContent());
    }

    // ---------------------------------------------------------- GET /api/me/settings

    public function testSettingsShowTheProfileAndTheMcpTokenReadOnly(): void
    {
        $alice = $this->register('alice@example.com', 'Alice', $this->storeAvatar(self::PNG));
        $token = $this->mcpTokens()->reveal($alice);
        $this->login('alice@example.com', self::PASSWORD);

        $this->client->request('GET', '/api/me/settings');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([
            'id' => $alice->getId(),
            'email' => 'alice@example.com',
            'name' => 'Alice',
            'avatar' => self::assertVersionedAvatarUrl($alice->getId(), $this->responseJson()['avatar'] ?? null),
            'mcpToken' => $token,
        ], $this->responseJson());
    }

    public function testSettingsReflectANameChange(): void
    {
        $this->register('alice@example.com', 'Alice');
        $this->login('alice@example.com', self::PASSWORD);
        $this->client->jsonRequest('PATCH', '/api/me', ['name' => 'Alice Martin']);
        self::assertResponseStatusCodeSame(200);

        $this->client->request('GET', '/api/me/settings');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Alice Martin', $this->responseJson()['name']);
    }

    public function testSettingsRequireAuthentication(): void
    {
        $this->register('alice@example.com', 'Alice');

        $this->client->request('GET', '/api/me/settings');

        $this->assertUnauthorizedJson();
    }

    public function testMcpTokenIsOnlyExposedByTheSettings(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $token = $this->mcpTokens()->reveal($alice);

        $this->login('alice@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(200);
        $loginContent = (string) $this->client->getResponse()->getContent();

        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(200);
        $meContent = (string) $this->client->getResponse()->getContent();

        $this->client->jsonRequest('PATCH', '/api/me', ['name' => 'Alice Martin']);
        self::assertResponseStatusCodeSame(200);
        $patchContent = (string) $this->client->getResponse()->getContent();

        foreach ([$loginContent, $meContent, $patchContent] as $content) {
            self::assertStringNotContainsString($token, $content);
            self::assertStringNotContainsString('mcpToken', $content);
        }
    }

    // ------------------------------------------------------- read-only email/token

    public function testNoRouteChangesTheEmailOrTheMcpToken(): void
    {
        /** @var RouterInterface $router */
        $router = static::getContainer()->get('router');
        $mutating = ['POST', 'PUT', 'PATCH', 'DELETE'];

        foreach ($router->getRouteCollection() as $name => $route) {
            if (1 !== preg_match('#^/api/me/(email|mcp[-_]?token)(/|$)#i', $route->getPath())) {
                continue;
            }
            $methods = $route->getMethods();
            // A route without methods accepts every method, mutating ones included.
            self::assertNotEmpty($methods, sprintf('Route "%s" (%s) accepts any method.', $name, $route->getPath()));
            self::assertSame([], array_values(array_intersect($methods, $mutating)), sprintf('Route "%s" (%s) must not change it.', $name, $route->getPath()));
        }
    }

    #[DataProvider('readOnlyMutations')]
    public function testEmailAndMcpTokenCannotBeChangedOverHttp(string $method, string $path): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $tokenHash = $alice->getMcpTokenHash();
        $this->login('alice@example.com', self::PASSWORD);

        $this->client->jsonRequest($method, $path, ['email' => 'intruder@example.com', 'mcpToken' => 'forged-token']);

        self::assertContains($this->client->getResponse()->getStatusCode(), [404, 405]);
        $reloaded = $this->findDeveloper($alice->getId());
        self::assertSame('alice@example.com', $reloaded->getEmail());
        self::assertSame($tokenHash, $reloaded->getMcpTokenHash());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function readOnlyMutations(): iterable
    {
        foreach (['/api/me/email', '/api/me/mcp-token'] as $path) {
            foreach (['POST', 'PUT', 'PATCH'] as $method) {
                yield $method.' '.$path => [$method, $path];
            }
        }
    }

    // ---------------------------------------------------------------------- helpers

    /** Another valid 1x1 PNG, with different bytes than self::PNG. */
    private static function otherPng(): string
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==', true);
        if (false === $png) {
            throw new \LogicException('The alternative PNG fixture is not valid base64.');
        }

        return $png;
    }

    private function assertRevalidatedEveryTime(): void
    {
        $cacheControl = (string) $this->client->getResponse()->headers->get('Cache-Control');
        self::assertMatchesRegularExpression('/\bno-(cache|store)\b/', $cacheControl);
    }

    private function assertUnauthorizedJson(): void
    {
        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
    }

    private function register(string $email, string $name, ?string $avatar = null): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, self::PASSWORD, $avatar);
    }

    /**
     * Stores an avatar directly in the storage and returns its reference.
     */
    private function storeAvatar(string $content): string
    {
        return $this->avatarStorage()->store(new \SplFileInfo($this->temporaryFile($content)));
    }

    private function uploadAvatar(string $content): void
    {
        $file = new UploadedFile($this->temporaryFile($content), 'avatar.png', 'image/png', null, true);

        $this->client->request('POST', '/api/me/avatar', [], ['avatar' => $file]);
    }

    private function temporaryFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-upload-');
        self::assertNotFalse($path);
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return $path;
    }

    private function login(string $email, string $password): void
    {
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => $password]);
    }

    private function findDeveloper(?int $id): Developer
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        $developer = $entityManager->find(Developer::class, $id);
        self::assertNotNull($developer);

        return $developer;
    }

    private function avatarStorage(): AvatarStorage
    {
        return static::getContainer()->get(AvatarStorage::class);
    }

    private function mcpTokens(): McpTokenManager
    {
        return static::getContainer()->get(McpTokenManager::class);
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
