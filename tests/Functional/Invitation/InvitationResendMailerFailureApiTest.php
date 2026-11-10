<?php

namespace App\Tests\Functional\Invitation;

use App\Entity\Developer;
use App\Entity\Invitation;
use App\Repository\InvitationRepository;
use App\Service\Developer\DeveloperRegistration;
use App\Tests\Integration\Mailer\FailingMailerTransport;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mime\Email;

/**
 * TASK 133: POST /api/invitations when the invitation email cannot be sent.
 *
 * The mailer failure is reported to the caller as 503 Service Unavailable with a JSON
 * {"error": string} body (same error shape as the other invitation errors; 503 as
 * GET /api/health when a dependency is down): nothing was invited, retrying later may
 * work. The previous link of a re-sent invitation stays usable.
 */
final class InvitationResendMailerFailureApiTest extends WebTestCase
{
    private KernelBrowser $client;
    private FailingMailerTransport $mailer;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Same container (and event dispatcher) for every request of a test.
        $this->client->disableReboot();
        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $this->mailer = FailingMailerTransport::install($dispatcher);
    }

    public function testFailedResendAnswersServiceUnavailable(): void
    {
        $this->loginAs('alice@example.com', 'Alice');
        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'carol@example.com']);
        self::assertResponseStatusCodeSame(201);
        $this->mailer->fail();

        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'carol@example.com']);

        self::assertResponseStatusCodeSame(503);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $body = $this->responseJson();
        self::assertSame(['error'], array_keys($body));
        self::assertIsString($body['error']);
        self::assertNotSame('', $body['error']);
        // The transport's internal message is not leaked to the client.
        self::assertStringNotContainsString(FailingMailerTransport::ERROR, $body['error']);
    }

    public function testFailedResendKeepsThePreviousLinkUsable(): void
    {
        $this->loginAs('alice@example.com', 'Alice');
        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'carol@example.com']);
        self::assertResponseStatusCodeSame(201);
        $firstId = $this->responseJson()['id'];
        $firstEmail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $firstEmail);
        $firstToken = $this->tokenFrom($firstEmail);
        $this->mailer->fail();

        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'carol@example.com']);
        self::assertResponseStatusCodeSame(503);
        // Mailer assertions only see the emails of the last request: the failed resend sent none.
        self::assertEmailCount(0);

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/invitations/'.$firstToken);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['email' => 'carol@example.com'], $this->responseJson());

        $pending = $this->pendingInvitations('carol@example.com');
        self::assertCount(1, $pending);
        self::assertSame($firstId, $pending[0]->getId());
    }

    public function testFailedFirstInvitationAnswersServiceUnavailableAndInvitesNobody(): void
    {
        $this->loginAs('alice@example.com', 'Alice');
        $this->mailer->fail();

        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'carol@example.com']);

        self::assertResponseStatusCodeSame(503);
        self::assertEmailCount(0);
        self::assertSame([], $this->pendingInvitations('carol@example.com'));
    }

    public function testSuccessfulResendAfterAFailureKillsThePreviousLink(): void
    {
        $this->loginAs('alice@example.com', 'Alice');
        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'carol@example.com']);
        self::assertResponseStatusCodeSame(201);
        $firstEmail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $firstEmail);
        $firstToken = $this->tokenFrom($firstEmail);
        $this->mailer->fail();
        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'carol@example.com']);
        self::assertResponseStatusCodeSame(503);
        $this->mailer->recover();

        $this->client->jsonRequest('POST', '/api/invitations', ['email' => 'carol@example.com']);

        self::assertResponseStatusCodeSame(201);
        // Mailer assertions only see the emails of the last request.
        self::assertEmailCount(1);
        $secondEmail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $secondEmail);
        $secondToken = $this->tokenFrom($secondEmail);
        self::assertNotSame($firstToken, $secondToken);

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/invitations/'.$firstToken);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/api/invitations/'.$secondToken);
        self::assertResponseStatusCodeSame(200);
    }

    private function loginAs(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = static::getContainer()->get(DeveloperRegistration::class);
        $developer = $registration->register($email, $name, 'S3cret-password!');
        $this->client->loginUser($developer);

        return $developer;
    }

    /**
     * @return list<Invitation>
     */
    private function pendingInvitations(string $email): array
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        /** @var InvitationRepository $repository */
        $repository = $entityManager->getRepository(Invitation::class);

        return $repository->findPendingByEmail($email);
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
