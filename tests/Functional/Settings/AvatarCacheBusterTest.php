<?php

namespace App\Tests\Functional\Settings;

use App\Entity\Developer;
use App\Service\Developer\AvatarStorage;
use App\Service\Developer\DeveloperRegistration;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * TASK 081: the avatar URL carries a cache-buster, so a replaced avatar appears immediately
 * everywhere in the SPA (a browser keeps an image in memory for the lifetime of the page as long as
 * its URL does not change, whatever the Cache-Control header says).
 *
 * Contract:
 * - every developer representation exposes the avatar as "/api/developers/{id}/avatar" followed by
 *   a query string version ("?v=..."), derived from the stored avatar: the URL is stable while the
 *   avatar does not change (renaming keeps it), and changes as soon as the avatar is replaced;
 * - POST /api/me/avatar answers the new URL, and GET /api/me, GET /api/me/settings,
 *   GET /api/developers, GET /api/developers/assignable all expose that same new URL;
 * - the versioned URL serves the current image (200); the version is only a cache-buster,
 *   the bare URL keeps serving the current image too.
 */
final class AvatarCacheBusterTest extends WebTestCase
{
    use TestStorageDirectoryTrait;

    private const string PASSWORD = 'S3cret-password!';

    /** 1x1 transparent PNG. */
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82";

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

    public function testReplacingTheAvatarChangesItsUrl(): void
    {
        $alice = $this->register('alice@example.com', 'Alice', $this->storeAvatar(self::PNG));
        $this->login('alice@example.com');

        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(200);
        $oldUrl = $this->responseJson()['avatar'];
        $this->assertVersionedAvatarUrl($alice, $oldUrl);

        $this->uploadAvatar(self::otherPng());

        self::assertResponseStatusCodeSame(200);
        $newUrl = $this->responseJson()['avatar'];
        $this->assertVersionedAvatarUrl($alice, $newUrl);
        self::assertNotSame($oldUrl, $newUrl, 'The avatar URL must change when the avatar is replaced.');

        $this->client->request('GET', $newUrl);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::otherPng(), $this->client->getInternalResponse()->getContent());
    }

    public function testFirstUploadAlsoGivesAVersionedUrl(): void
    {
        $alice = $this->register('alice@example.com', 'Alice');
        $this->login('alice@example.com');

        $this->uploadAvatar(self::PNG);

        self::assertResponseStatusCodeSame(200);
        $url = $this->responseJson()['avatar'];
        $this->assertVersionedAvatarUrl($alice, $url);

        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::PNG, $this->client->getInternalResponse()->getContent());
    }

    public function testEveryDeveloperViewExposesTheNewUrlAfterReplacement(): void
    {
        $alice = $this->register('alice@example.com', 'Alice', $this->storeAvatar(self::PNG));
        $this->register('bob@example.com', 'Bob');
        $this->login('alice@example.com');

        $this->uploadAvatar(self::otherPng());
        self::assertResponseStatusCodeSame(200);
        $newUrl = $this->responseJson()['avatar'];
        $this->assertVersionedAvatarUrl($alice, $newUrl);

        $this->client->request('GET', '/api/me');
        self::assertSame($newUrl, $this->responseJson()['avatar']);

        $this->client->request('GET', '/api/me/settings');
        self::assertSame($newUrl, $this->responseJson()['avatar']);

        // Another developer sees the new URL in the developer lists.
        $this->client->request('POST', '/api/logout');
        $this->login('bob@example.com');
        self::assertResponseStatusCodeSame(200);

        foreach (['/api/developers', '/api/developers/assignable'] as $list) {
            $this->client->request('GET', $list);
            self::assertResponseStatusCodeSame(200);
            $row = $this->rowOf($alice, $this->responseJson());
            self::assertSame($newUrl, $row['avatar'], $list);
        }

        $this->client->request('GET', $newUrl);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::otherPng(), $this->client->getInternalResponse()->getContent());
    }

    public function testTheUrlIsStableWhileTheAvatarDoesNotChange(): void
    {
        $alice = $this->register('alice@example.com', 'Alice', $this->storeAvatar(self::PNG));
        $this->login('alice@example.com');

        $this->client->request('GET', '/api/me');
        $url = $this->responseJson()['avatar'];
        $this->assertVersionedAvatarUrl($alice, $url);

        $this->client->jsonRequest('PATCH', '/api/me', ['name' => 'Alice Martin']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($url, $this->responseJson()['avatar']);

        $this->client->request('GET', '/api/me/settings');
        self::assertSame($url, $this->responseJson()['avatar']);
    }

    public function testRejectedUploadKeepsTheUrl(): void
    {
        $this->register('alice@example.com', 'Alice', $this->storeAvatar(self::PNG));
        $this->login('alice@example.com');

        $this->client->request('GET', '/api/me');
        $url = $this->responseJson()['avatar'];

        $this->uploadAvatar("This is not an image.\n");
        self::assertResponseStatusCodeSame(422);

        $this->client->request('GET', '/api/me');
        self::assertSame($url, $this->responseJson()['avatar']);
    }

    // ---------------------------------------------------------------------- helpers

    private function assertVersionedAvatarUrl(Developer $developer, mixed $url): void
    {
        self::assertIsString($url);
        self::assertMatchesRegularExpression(
            '#^/api/developers/'.$developer->getId().'/avatar\?v=[A-Za-z0-9_-]+$#',
            $url,
            'The avatar URL must carry a "?v=" cache-buster.',
        );
    }

    /**
     * @param array<mixed> $list
     *
     * @return array<string, mixed>
     */
    private function rowOf(Developer $developer, array $list): array
    {
        foreach ($list as $row) {
            if (\is_array($row) && ($row['id'] ?? null) === $developer->getId()) {
                return $row;
            }
        }
        self::fail(sprintf('Developer %d not listed.', $developer->getId()));
    }

    /** Another valid 1x1 PNG, with different bytes than self::PNG. */
    private static function otherPng(): string
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==', true);
        if (false === $png) {
            throw new \LogicException('The alternative PNG fixture is not valid base64.');
        }

        return $png;
    }

    private function register(string $email, string $name, ?string $avatar = null): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, self::PASSWORD, $avatar);
    }

    private function storeAvatar(string $content): string
    {
        /** @var AvatarStorage $storage */
        $storage = static::getContainer()->get(AvatarStorage::class);

        return $storage->store(new \SplFileInfo($this->temporaryFile($content)));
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

    private function login(string $email): void
    {
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => self::PASSWORD]);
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
