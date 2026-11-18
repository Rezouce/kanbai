<?php

namespace App\Tests\Functional\AccountCreation;

use App\Entity\Developer;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use App\Service\Invitation\InvitationSender;
use App\Service\Invitation\IssuedInvitation;
use App\Tests\Functional\VersionedAvatarUrlTrait;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * TASK 014: POST /api/invitations/{token}/accept (public, multipart/form-data).
 *
 * Fields: "name", "password", optional file "avatar" (image). Any "email" field is
 * ignored: the account email is always the invitation's email.
 * - 201 + DeveloperView {"id", "email", "name", "avatar"}; "avatar" is
 *   "/api/developers/{id}/avatar?v=<version>" when an avatar was uploaded, null otherwise;
 * - 422 for a blank/missing name or password, or a non-image avatar (nothing created);
 * - 404 {"error"} for an unknown, invalidated or already consumed token.
 *
 * GET /api/developers/{id}/avatar (authenticated): 200 with the image bytes and an
 * image content type; 404 {"error"} when the developer has no avatar.
 */
final class InvitationAcceptanceControllerTest extends WebTestCase
{
    use TestStorageDirectoryTrait;
    use VersionedAvatarUrlTrait;

    private const string PASSWORD = 'S3cret-password!';

    /** Smallest valid PNG (1x1 transparent pixel). */
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82";

    private KernelBrowser $client;
    private Developer $inviter;

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();

        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $this->inviter = $registration->register('inviter@example.com', 'Inviter', self::PASSWORD);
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

    public function testAnonymousVisitorCreatesTheirAccount(): void
    {
        $issued = $this->invite('newcomer@example.com');

        $this->accept($issued->token, ['name' => 'Newcomer', 'password' => self::PASSWORD]);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $body = $this->responseJson();
        self::assertSame(['id', 'email', 'name', 'avatar'], array_keys($body));
        self::assertIsInt($body['id']);
        self::assertSame('newcomer@example.com', $body['email']);
        self::assertSame('Newcomer', $body['name']);
        self::assertNull($body['avatar']);

        $developer = $this->findDeveloper('newcomer@example.com');
        self::assertNotNull($developer);
        self::assertSame($body['id'], $developer->getId());
        self::assertTrue($developer->isActive());
    }

    public function testCreatedAccountCanLogIn(): void
    {
        $issued = $this->invite('newcomer@example.com');
        $this->accept($issued->token, ['name' => 'Newcomer', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(201);
        $id = $this->responseJson()['id'];

        $this->login('newcomer@example.com', self::PASSWORD);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($id, $this->responseJson()['id']);
    }

    public function testCreatedAccountGetsAnMcpTokenAndTheResponseDoesNotExposeSecrets(): void
    {
        $issued = $this->invite('newcomer@example.com');
        $this->accept($issued->token, ['name' => 'Newcomer', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(201);
        $content = (string) $this->client->getResponse()->getContent();

        $developer = $this->findDeveloper('newcomer@example.com');
        self::assertNotNull($developer);
        /** @var McpTokenManager $tokens */
        $tokens = static::getContainer()->get(McpTokenManager::class);
        $token = $tokens->reveal($developer);
        self::assertNotSame('', $token);

        foreach ([$token, (string) $developer->getPassword(), self::PASSWORD, $issued->token] as $secret) {
            self::assertStringNotContainsString($secret, $content);
            self::assertStringNotContainsString(json_encode($secret, \JSON_THROW_ON_ERROR), $content);
        }
    }

    public function testEmailSentInTheRequestIsIgnored(): void
    {
        $issued = $this->invite('newcomer@example.com');

        $this->accept($issued->token, [
            'email' => 'intruder@example.com',
            'name' => 'Newcomer',
            'password' => self::PASSWORD,
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('newcomer@example.com', $this->responseJson()['email']);
        self::assertNull($this->findDeveloper('intruder@example.com'));
        self::assertNotNull($this->findDeveloper('newcomer@example.com'));
    }

    public function testTokenCannotBeReusedOnceConsumed(): void
    {
        $issued = $this->invite('newcomer@example.com');
        $this->accept($issued->token, ['name' => 'Newcomer', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(201);

        $this->accept($issued->token, ['name' => 'Someone else', 'password' => 'An0ther-password!']);
        $this->assertNotFoundJson();

        $this->client->request('GET', '/api/invitations/'.$issued->token);
        self::assertResponseStatusCodeSame(404);

        self::assertSame('Newcomer', $this->findDeveloper('newcomer@example.com')?->getName());
    }

    public function testUnknownTokenIsNotFound(): void
    {
        $this->accept('this-token-does-not-exist', ['name' => 'Newcomer', 'password' => self::PASSWORD]);

        $this->assertNotFoundJson();
    }

    public function testInvalidatedTokenIsNotFound(): void
    {
        $first = $this->invite('newcomer@example.com');
        $this->invite('newcomer@example.com');

        $this->accept($first->token, ['name' => 'Newcomer', 'password' => self::PASSWORD]);

        $this->assertNotFoundJson();
        self::assertNull($this->findDeveloper('newcomer@example.com'));
    }

    /**
     * @param array<string, string> $fields
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidFields')]
    public function testInvalidFieldsAreRejectedAndTheInvitationStaysUsable(array $fields): void
    {
        $issued = $this->invite('newcomer@example.com');

        $this->accept($issued->token, $fields);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->findDeveloper('newcomer@example.com'));

        $this->client->request('GET', '/api/invitations/'.$issued->token);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('newcomer@example.com', $this->responseJson()['email']);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function invalidFields(): iterable
    {
        yield 'missing name' => [['password' => self::PASSWORD]];
        yield 'empty name' => [['name' => '', 'password' => self::PASSWORD]];
        yield 'whitespace name' => [['name' => '   ', 'password' => self::PASSWORD]];
        yield 'missing password' => [['name' => 'Newcomer']];
        yield 'empty password' => [['name' => 'Newcomer', 'password' => '']];
        // TASK 191: same rule as the SPA (password.trim() === ''), the stored value is not trimmed.
        yield 'whitespace password' => [['name' => 'Newcomer', 'password' => str_repeat(' ', 12)]];
    }

    public function testAvatarIsStoredAndServed(): void
    {
        $issued = $this->invite('newcomer@example.com');

        $this->accept(
            $issued->token,
            ['name' => 'Newcomer', 'password' => self::PASSWORD],
            ['avatar' => $this->upload(self::PNG, 'me.png', 'image/png')],
        );

        self::assertResponseStatusCodeSame(201);
        $body = $this->responseJson();
        $avatarUrl = self::assertVersionedAvatarUrl($body['id'], $body['avatar']);

        $developer = $this->findDeveloper('newcomer@example.com');
        self::assertNotNull($developer);
        self::assertNotNull($developer->getAvatar());

        $this->login('newcomer@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($avatarUrl, $this->responseJson()['avatar']);

        $this->client->request('GET', $avatarUrl);

        self::assertResponseStatusCodeSame(200);
        self::assertStringStartsWith('image/png', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame(self::PNG, $this->client->getInternalResponse()->getContent());
    }

    public function testNonImageAvatarIsRejected(): void
    {
        $issued = $this->invite('newcomer@example.com');

        $this->accept(
            $issued->token,
            ['name' => 'Newcomer', 'password' => self::PASSWORD],
            ['avatar' => $this->upload("This is not an image.\n", 'me.png', 'image/png')],
        );

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->findDeveloper('newcomer@example.com'));

        $this->client->request('GET', '/api/invitations/'.$issued->token);
        self::assertResponseStatusCodeSame(200);
    }

    /** An SVG can carry scripts (stored XSS once served): only raster formats are accepted. */
    public function testSvgAvatarIsRejected(): void
    {
        $issued = $this->invite('newcomer@example.com');

        $this->accept(
            $issued->token,
            ['name' => 'Newcomer', 'password' => self::PASSWORD],
            ['avatar' => $this->upload(
                '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><script>alert(1)</script></svg>',
                'me.svg',
                'image/svg+xml',
            )],
        );

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->findDeveloper('newcomer@example.com'));

        $this->client->request('GET', '/api/invitations/'.$issued->token);
        self::assertResponseStatusCodeSame(200);
    }

    public function testAvatarRequiresAuthentication(): void
    {
        $issued = $this->invite('newcomer@example.com');
        $this->accept(
            $issued->token,
            ['name' => 'Newcomer', 'password' => self::PASSWORD],
            ['avatar' => $this->upload(self::PNG, 'me.png', 'image/png')],
        );
        self::assertResponseStatusCodeSame(201);
        $avatarUrl = $this->responseJson()['avatar'];
        self::assertIsString($avatarUrl);

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $avatarUrl);

        self::assertResponseStatusCodeSame(401);
    }

    public function testAvatarOfADeveloperWithoutAvatarIsNotFound(): void
    {
        $this->login('inviter@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(200);

        $this->client->request('GET', '/api/developers/'.$this->inviter->getId().'/avatar');

        $this->assertNotFoundJson();
    }

    private function invite(string $email): IssuedInvitation
    {
        /** @var InvitationSender $sender */
        $sender = static::getContainer()->get(InvitationSender::class);

        return $sender->invite($this->inviter, $email);
    }

    /**
     * @param array<string, string>       $fields
     * @param array<string, UploadedFile> $files
     */
    private function accept(string $token, array $fields, array $files = []): void
    {
        $this->client->request('POST', '/api/invitations/'.$token.'/accept', $fields, $files);
    }

    private function login(string $email, string $password): void
    {
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => $password]);
    }

    private function assertNotFoundJson(): void
    {
        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertArrayHasKey('error', $this->responseJson());
    }

    private function findDeveloper(string $email): ?Developer
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return $entityManager->getRepository(Developer::class)->findOneByEmail($email);
    }

    private function upload(string $content, string $originalName, string $mimeType): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'kanbai-upload-');
        self::assertNotFalse($path);
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, $originalName, $mimeType, null, true);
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
