<?php

namespace App\Tests\Functional\PasswordReset;

use App\Entity\Developer;
use App\Service\Developer\DeveloperRegistration;
use App\Tests\Integration\PasswordReset\PasswordResetRawRow;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;

/**
 * Public password reset endpoints:
 * - POST /api/password-resets {"email"}: always 202 (no account enumeration), 422 for an
 *   invalid email; mails "<DEFAULT_URI>/reset-password/<token>" to an active developer.
 * - GET /api/password-resets/{token}: 200 {"valid": true} when usable, 404 {"error"} otherwise.
 * - POST /api/password-resets/{token} {"password"}: 204, 422 for a blank password,
 *   404 {"error"} for an unknown/used/invalidated/expired token.
 */
final class PasswordResetApiTest extends WebTestCase
{
    private const string OLD_PASSWORD = 'S3cret-password!';
    private const string NEW_PASSWORD = 'N3w-password-2026!';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testRequestForAnActiveDeveloperIsAcceptedAndSendsTheLink(): void
    {
        $this->registerDeveloper('alice@example.com');

        $this->client->jsonRequest('POST', '/api/password-resets', ['email' => ' Alice@Example.COM ']);

        self::assertResponseStatusCodeSame(202);
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertEmailAddressContains($email, 'To', 'alice@example.com');
        $token = PasswordResetRawRow::tokenFrom($email);
        self::assertStringNotContainsString($token, (string) $this->client->getResponse()->getContent());
    }

    public function testUnknownEmailGetsTheSameResponseAndNoEmail(): void
    {
        $this->registerDeveloper('alice@example.com');
        $this->client->jsonRequest('POST', '/api/password-resets', ['email' => 'alice@example.com']);
        self::assertResponseStatusCodeSame(202);
        $knownBody = (string) $this->client->getResponse()->getContent();

        $this->client->jsonRequest('POST', '/api/password-resets', ['email' => 'nobody@example.com']);

        self::assertResponseStatusCodeSame(202);
        self::assertSame($knownBody, (string) $this->client->getResponse()->getContent());
        self::assertEmailCount(0);
    }

    public function testDeactivatedAccountGetsTheSameResponseAndNoEmail(): void
    {
        $bob = $this->registerDeveloper('bob@example.com');
        $bob->deactivate();
        $this->entityManager()->flush();

        $this->client->jsonRequest('POST', '/api/password-resets', ['email' => 'bob@example.com']);

        self::assertResponseStatusCodeSame(202);
        self::assertEmailCount(0);
        self::assertSame(0, PasswordResetRawRow::count($this->entityManager()));
    }

    #[DataProvider('invalidEmails')]
    public function testInvalidEmailIsRejected(string $email): void
    {
        $this->registerDeveloper('alice@example.com');

        $this->client->jsonRequest('POST', '/api/password-resets', ['email' => $email]);

        self::assertResponseStatusCodeSame(422);
        self::assertEmailCount(0);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidEmails(): iterable
    {
        yield 'empty' => [''];
        yield 'not an email' => ['not-an-email'];
    }

    public function testUsableTokenIsReadableAnonymously(): void
    {
        $token = $this->requestToken('alice@example.com');

        $this->client->request('GET', '/api/password-resets/'.$token);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['valid' => true], $this->responseJson());
    }

    public function testUnknownTokenIsNotFound(): void
    {
        $this->client->request('GET', '/api/password-resets/unknown-token-0123456789abcdefghijklmnopqrstu');

        $this->assertNotFoundJson();
    }

    public function testResetReplacesThePasswordAndKillsTheLink(): void
    {
        $token = $this->requestToken('alice@example.com');

        $this->client->jsonRequest('POST', '/api/password-resets/'.$token, ['password' => self::NEW_PASSWORD]);

        self::assertResponseStatusCodeSame(204);

        $this->login('alice@example.com', self::OLD_PASSWORD);
        self::assertResponseStatusCodeSame(401);

        $this->login('alice@example.com', self::NEW_PASSWORD);
        self::assertResponseStatusCodeSame(200);

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/password-resets/'.$token);
        $this->assertNotFoundJson();
    }

    public function testLinkCannotBeUsedTwice(): void
    {
        $token = $this->requestToken('alice@example.com');
        $this->client->jsonRequest('POST', '/api/password-resets/'.$token, ['password' => self::NEW_PASSWORD]);
        self::assertResponseStatusCodeSame(204);

        $this->client->jsonRequest('POST', '/api/password-resets/'.$token, ['password' => 'Y3t-another-password!']);

        $this->assertNotFoundJson();
        $this->login('alice@example.com', 'Y3t-another-password!');
        self::assertResponseStatusCodeSame(401);
        $this->login('alice@example.com', self::NEW_PASSWORD);
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * @param array<string, string> $payload
     */
    #[DataProvider('blankPasswords')]
    public function testBlankPasswordIsRejectedAndTheLinkStaysUsable(array $payload): void
    {
        $token = $this->requestToken('alice@example.com');

        $this->client->jsonRequest('POST', '/api/password-resets/'.$token, $payload);

        self::assertResponseStatusCodeSame(422);

        $this->client->request('GET', '/api/password-resets/'.$token);
        self::assertResponseStatusCodeSame(200);

        $this->login('alice@example.com', self::OLD_PASSWORD);
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function blankPasswords(): iterable
    {
        yield 'empty password' => [['password' => '']];
        yield 'missing password' => [[]];
        // TASK 191: same rule as the SPA (password.trim() === '').
        yield 'whitespace password' => [['password' => str_repeat(' ', 12)]];
    }

    /**
     * TASK 191: only the "not blank" rule ignores the surrounding spaces, the stored
     * password is not trimmed.
     */
    public function testPasswordIsStoredWithoutTrimming(): void
    {
        $token = $this->requestToken('alice@example.com');
        $padded = '  '.self::NEW_PASSWORD.'  ';

        $this->client->jsonRequest('POST', '/api/password-resets/'.$token, ['password' => $padded]);
        self::assertResponseStatusCodeSame(204);

        $this->login('alice@example.com', self::NEW_PASSWORD);
        self::assertResponseStatusCodeSame(401);
        $this->login('alice@example.com', $padded);
        self::assertResponseStatusCodeSame(200);
    }

    public function testUnknownTokenCannotResetAPassword(): void
    {
        $this->registerDeveloper('alice@example.com');

        $this->client->jsonRequest('POST', '/api/password-resets/unknown-token-0123456789abcdefghijklmnopqrstu', ['password' => self::NEW_PASSWORD]);

        $this->assertNotFoundJson();
        $this->login('alice@example.com', self::OLD_PASSWORD);
        self::assertResponseStatusCodeSame(200);
    }

    public function testNewRequestInvalidatesThePreviousLink(): void
    {
        $first = $this->requestToken('alice@example.com');
        $second = $this->requestToken('alice@example.com');

        $this->client->request('GET', '/api/password-resets/'.$first);
        $this->assertNotFoundJson();

        $this->client->jsonRequest('POST', '/api/password-resets/'.$first, ['password' => self::NEW_PASSWORD]);
        $this->assertNotFoundJson();

        $this->client->request('GET', '/api/password-resets/'.$second);
        self::assertResponseStatusCodeSame(200);
    }

    public function testLinkOlderThanOneHourIsNotFound(): void
    {
        $token = $this->requestToken('alice@example.com');
        $this->ageToken($token, 61);

        $this->client->request('GET', '/api/password-resets/'.$token);
        $this->assertNotFoundJson();

        $this->client->jsonRequest('POST', '/api/password-resets/'.$token, ['password' => self::NEW_PASSWORD]);
        $this->assertNotFoundJson();

        $this->login('alice@example.com', self::OLD_PASSWORD);
        self::assertResponseStatusCodeSame(200);
    }

    public function testLinkYoungerThanOneHourStillWorks(): void
    {
        $token = $this->requestToken('alice@example.com');
        $this->ageToken($token, 59);

        $this->client->request('GET', '/api/password-resets/'.$token);
        self::assertResponseStatusCodeSame(200);

        $this->client->jsonRequest('POST', '/api/password-resets/'.$token, ['password' => self::NEW_PASSWORD]);
        self::assertResponseStatusCodeSame(204);

        $this->login('alice@example.com', self::NEW_PASSWORD);
        self::assertResponseStatusCodeSame(200);
    }

    private function requestToken(string $email): string
    {
        if (null === $this->entityManager()->getRepository(Developer::class)->findOneBy(['email' => $email])) {
            $this->registerDeveloper($email);
        }

        $this->client->jsonRequest('POST', '/api/password-resets', ['email' => $email]);
        self::assertResponseStatusCodeSame(202);
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);

        return PasswordResetRawRow::tokenFrom($message);
    }

    private function ageToken(string $token, int $minutes): void
    {
        $resetToken = PasswordResetRawRow::findByToken($this->entityManager(), $token);
        self::assertNotNull($resetToken);

        PasswordResetRawRow::ageBy($this->entityManager(), (int) $resetToken->getId(), $minutes);
    }

    private function registerDeveloper(string $email): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, 'Developer', self::OLD_PASSWORD);
    }

    private function login(string $email, string $password): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => $password]);
    }

    private function assertNotFoundJson(): void
    {
        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $body = $this->responseJson();
        self::assertArrayHasKey('error', $body);
        self::assertIsString($body['error']);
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
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
