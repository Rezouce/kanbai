<?php

namespace App\Tests\Functional\Security;

use App\Entity\Developer;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Invitation\InvitationSender;
use App\Tests\Integration\PasswordReset\PasswordResetRawRow;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;

/**
 * TASK 131: a password chosen by a developer has at least 12 characters.
 *
 * - POST /api/invitations/{token}/accept with a shorter password: 422, no account is
 *   created and the invitation stays usable; exactly 12 characters: 201.
 * - POST /api/password-resets/{token} with a shorter password: 422, the link stays usable
 *   and the old password still works; exactly 12 characters: 204.
 */
final class PasswordMinimumLengthTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';
    private const string TWELVE_CHARACTERS = 'Abcdefgh-123';

    private KernelBrowser $client;
    private DeveloperRegistration $registration;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->registration = static::getContainer()->get(DeveloperRegistration::class);
    }

    #[DataProvider('tooShortPasswords')]
    public function testAccountCreationRejectsATooShortPassword(string $password): void
    {
        $token = $this->invite('newcomer@example.com');

        $this->client->request('POST', '/api/invitations/'.$token.'/accept', ['name' => 'Newcomer', 'password' => $password]);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->findDeveloper('newcomer@example.com'));

        $this->client->request('GET', '/api/invitations/'.$token);
        self::assertResponseStatusCodeSame(200);
    }

    public function testAccountCreationAcceptsAPasswordOfExactlyTwelveCharacters(): void
    {
        self::assertSame(12, mb_strlen(self::TWELVE_CHARACTERS));
        $token = $this->invite('newcomer@example.com');

        $this->client->request('POST', '/api/invitations/'.$token.'/accept', ['name' => 'Newcomer', 'password' => self::TWELVE_CHARACTERS]);

        self::assertResponseStatusCodeSame(201);
        $this->login('newcomer@example.com', self::TWELVE_CHARACTERS);
        self::assertResponseStatusCodeSame(200);
    }

    #[DataProvider('tooShortPasswords')]
    public function testPasswordResetRejectsATooShortPassword(string $password): void
    {
        $this->registration->register('alice@example.com', 'Alice', self::PASSWORD);
        $token = $this->requestResetToken('alice@example.com');

        $this->client->jsonRequest('POST', '/api/password-resets/'.$token, ['password' => $password]);

        self::assertResponseStatusCodeSame(422);

        $this->client->request('GET', '/api/password-resets/'.$token);
        self::assertResponseStatusCodeSame(200);

        $this->login('alice@example.com', $password);
        self::assertResponseStatusCodeSame(401);
        $this->login('alice@example.com', self::PASSWORD);
        self::assertResponseStatusCodeSame(200);
    }

    public function testPasswordResetAcceptsAPasswordOfExactlyTwelveCharacters(): void
    {
        $this->registration->register('alice@example.com', 'Alice', self::PASSWORD);
        $token = $this->requestResetToken('alice@example.com');

        $this->client->jsonRequest('POST', '/api/password-resets/'.$token, ['password' => self::TWELVE_CHARACTERS]);

        self::assertResponseStatusCodeSame(204);
        $this->login('alice@example.com', self::TWELVE_CHARACTERS);
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function tooShortPasswords(): iterable
    {
        yield 'one character' => ['a'];
        yield 'eleven characters' => ['Abcdefgh-12'];
        // Length is counted in characters, not bytes: 11 multibyte characters are too short.
        yield 'eleven multibyte characters' => ['éééééééééé€'];
    }

    private function invite(string $email): string
    {
        $inviter = $this->registration->register('inviter@example.com', 'Inviter', self::PASSWORD);
        /** @var InvitationSender $sender */
        $sender = static::getContainer()->get(InvitationSender::class);

        return $sender->invite($inviter, $email)->token;
    }

    private function requestResetToken(string $email): string
    {
        $this->client->jsonRequest('POST', '/api/password-resets', ['email' => $email]);
        self::assertResponseStatusCodeSame(202);
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);

        return PasswordResetRawRow::tokenFrom($message);
    }

    private function login(string $email, string $password): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->jsonRequest('POST', '/api/login', ['email' => $email, 'password' => $password]);
    }

    private function findDeveloper(string $email): ?Developer
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return $entityManager->getRepository(Developer::class)->findOneBy(['email' => $email]);
    }
}
