<?php

namespace App\Tests\Functional\Invitation;

use App\Entity\Developer;
use App\Entity\Invitation;
use App\Service\Developer\DeveloperRegistration;
use App\Tests\Integration\Invitation\InvitationRawRow;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;

/**
 * POST /api/invitations (authenticated) and GET /api/invitations/{token} (public).
 */
final class InvitationApiTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testAnonymousCannotInvite(): void
    {
        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'carol@example.com']);

        self::assertResponseStatusCodeSame(401);
        self::assertEmailCount(0);
        self::assertSame(0, $this->invitationCount());
    }

    public function testAuthenticatedDeveloperInvitesSomeone(): void
    {
        $alice = $this->loginAs('alice@example.com', 'Alice');

        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'Carol@Example.COM']);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $body = $this->responseJson();
        self::assertSame(['id', 'email'], array_keys($body));
        self::assertIsInt($body['id']);
        self::assertSame('carol@example.com', $body['email']);

        $invitation = $this->entityManager()->find(Invitation::class, $body['id']);
        self::assertNotNull($invitation);
        self::assertSame('carol@example.com', $invitation->getEmail());
        self::assertSame($alice->getId(), $invitation->getInvitedBy()->getId());
        self::assertTrue($invitation->isPending());
    }

    public function testInvitationEmailContainsTheAccountCreationLink(): void
    {
        $this->loginAs('alice@example.com', 'Alice');

        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'carol@example.com']);

        self::assertResponseStatusCodeSame(201);
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertEmailAddressContains($email, 'To', 'carol@example.com');

        $token = $this->tokenFrom($email);
        $invitation = $this->entityManager()->find(Invitation::class, $this->responseJson()['id']);
        self::assertNotNull($invitation);
        self::assertSame(hash('sha256', $token), $invitation->getTokenHash());
    }

    public function testResponseDoesNotExposeTheToken(): void
    {
        $this->loginAs('alice@example.com', 'Alice');

        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'carol@example.com']);

        self::assertResponseStatusCodeSame(201);
        $content = (string) $this->client->getResponse()->getContent();
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        $token = $this->tokenFrom($email);

        self::assertStringNotContainsString($token, $content);
        self::assertStringNotContainsString(hash('sha256', $token), $content);
    }

    public function testBlankEmailIsRejected(): void
    {
        $this->loginAs('alice@example.com', 'Alice');

        $this->client->jsonRequest('POST', '/api/invitations', ['email' => '']);

        self::assertResponseStatusCodeSame(422);
        self::assertEmailCount(0);
        self::assertSame(0, $this->invitationCount());
    }

    public function testInvalidEmailIsRejected(): void
    {
        $this->loginAs('alice@example.com', 'Alice');

        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'not-an-email']);

        self::assertResponseStatusCodeSame(422);
        self::assertEmailCount(0);
        self::assertSame(0, $this->invitationCount());
    }

    public function testEmailOfAnExistingAccountIsRefusedWithConflict(): void
    {
        $this->loginAs('alice@example.com', 'Alice');
        $this->registerDeveloper('bob@example.com', 'Bob');

        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'Bob@Example.com']);

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $body = $this->responseJson();
        self::assertArrayHasKey('error', $body);
        self::assertIsString($body['error']);
        self::assertEmailCount(0);
        self::assertSame(0, $this->invitationCount());
    }

    public function testEmailOfADeactivatedAccountIsRefusedWithConflict(): void
    {
        $this->loginAs('alice@example.com', 'Alice');
        $bob = $this->registerDeveloper('bob@example.com', 'Bob');
        $bob->deactivate();
        $this->entityManager()->flush();

        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'bob@example.com']);

        self::assertResponseStatusCodeSame(409);
        self::assertArrayHasKey('error', $this->responseJson());
        self::assertEmailCount(0);
    }

    public function testResendingToAPendingAddressIssuesANewLinkAndKillsTheOldOne(): void
    {
        $this->loginAs('alice@example.com', 'Alice');

        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'carol@example.com']);
        self::assertResponseStatusCodeSame(201);
        $firstEmail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $firstEmail);
        $firstToken = $this->tokenFrom($firstEmail);

        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'carol@example.com']);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('carol@example.com', $this->responseJson()['email']);
        $messages = self::getMailerMessages();
        self::assertNotEmpty($messages, 'Re-sending must send a new email.');
        $secondEmail = end($messages);
        self::assertInstanceOf(Email::class, $secondEmail);
        self::assertEmailAddressContains($secondEmail, 'To', 'carol@example.com');
        $secondToken = $this->tokenFrom($secondEmail);

        self::assertNotSame($firstToken, $secondToken);

        $this->client->request('GET', '/api/invitations/'.$firstToken);
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/api/invitations/'.$secondToken);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['email' => 'carol@example.com'], $this->responseJson());
    }

    public function testPendingInvitationIsReadableAnonymously(): void
    {
        $this->loginAs('alice@example.com', 'Alice');
        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'carol@example.com']);
        self::assertResponseStatusCodeSame(201);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        $token = $this->tokenFrom($email);

        $this->client->getCookieJar()->clear();

        $this->client->request('GET', '/api/invitations/'.$token);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['email' => 'carol@example.com'], $this->responseJson());
    }

    public function testUnknownTokenIsNotFound(): void
    {
        $this->client->request('GET', '/api/invitations/unknown-token-0123456789abcdefghijklmnopqrstu');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertIsArray($this->responseJson());
    }

    public function testConsumedInvitationIsNotFound(): void
    {
        $this->loginAs('alice@example.com', 'Alice');
        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'carol@example.com']);
        self::assertResponseStatusCodeSame(201);
        $id = $this->responseJson()['id'];
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        $token = $this->tokenFrom($email);

        InvitationRawRow::setDate($this->entityManager(), $id, 'consumedAt', '2026-01-01 12:00:00+00');
        $this->client->getCookieJar()->clear();

        $this->client->request('GET', '/api/invitations/'.$token);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
    }

    private function loginAs(string $email, string $name): Developer
    {
        $developer = $this->registerDeveloper($email, $name);
        $this->client->loginUser($developer);

        return $developer;
    }

    private function registerDeveloper(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, 'S3cret-password!');
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function invitationCount(): int
    {
        return $this->entityManager()->getRepository(Invitation::class)->count([]);
    }

    /**
     * Extracts the token from the absolute link "<DEFAULT_URI>/invitations/<token>" of the email.
     */
    private function tokenFrom(Email $email): string
    {
        $uri = $_SERVER['DEFAULT_URI'] ?? $_ENV['DEFAULT_URI'] ?? getenv('DEFAULT_URI');
        self::assertIsString($uri);
        $prefix = rtrim($uri, '/').'/invitations/';

        $body = (string) $email->getTextBody().(string) $email->getHtmlBody();
        self::assertSame(
            1,
            preg_match('#'.preg_quote($prefix, '#').'([A-Za-z0-9_-]{43,})#', $body, $matches),
            \sprintf('The email must contain the link "%s<token>".', $prefix),
        );

        return $matches[1];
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
