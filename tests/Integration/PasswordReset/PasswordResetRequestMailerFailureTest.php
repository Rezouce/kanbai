<?php

namespace App\Tests\Integration\PasswordReset;

use App\Entity\Developer;
use App\Entity\PasswordResetToken;
use App\Message\RequestPasswordReset;
use App\MessageHandler\RequestPasswordResetHandler;
use App\Repository\PasswordResetTokenRepository;
use App\Service\Developer\DeveloperRegistration;
use App\Service\PasswordReset\PasswordResetRequester;
use App\Service\PasswordReset\PasswordResetter;
use App\Service\PasswordReset\PasswordResetTokenResolver;
use App\Tests\Integration\Mailer\FailingMailerTransport;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * TASK 133: a new password reset request invalidates the previous link only once the new
 * email has been sent. If the mailer fails, the previous link stays usable and the
 * mailer's TransportExceptionInterface reaches the caller (the Messenger handler, so that
 * the message is retried, then kept in the "failed" transport).
 */
final class PasswordResetRequestMailerFailureTest extends KernelTestCase
{
    private const string NEW_PASSWORD = 'N3w-password-2026!';

    private PasswordResetRequester $requester;
    private PasswordResetTokenResolver $resolver;
    private EntityManagerInterface $entityManager;
    private FailingMailerTransport $mailer;
    private Developer $alice;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->requester = $container->get(PasswordResetRequester::class);
        $this->resolver = $container->get(PasswordResetTokenResolver::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = $container->get('event_dispatcher');
        $this->mailer = FailingMailerTransport::install($dispatcher);

        /** @var DeveloperRegistration $registration */
        $registration = $container->get(DeveloperRegistration::class);
        $this->alice = $registration->register('alice@example.com', 'Alice', 'S3cret-password!');
    }

    public function testFailedRequestReportsTheMailerError(): void
    {
        $this->requester->request('alice@example.com');
        $this->mailer->fail();

        try {
            $this->requester->request('alice@example.com');
            self::fail('The mailer failure must reach the caller.');
        } catch (TransportExceptionInterface $e) {
            self::assertSame(FailingMailerTransport::ERROR, $e->getMessage());
        }
    }

    public function testFailedRequestIsReportedByTheMessageHandler(): void
    {
        $this->requester->request('alice@example.com');
        $this->mailer->fail();

        /** @var RequestPasswordResetHandler $handler */
        $handler = self::getContainer()->get(RequestPasswordResetHandler::class);

        $this->expectException(TransportExceptionInterface::class);

        $handler(new RequestPasswordReset('alice@example.com'));
    }

    public function testFailedRequestKeepsThePreviousLinkUsable(): void
    {
        $this->requester->request('alice@example.com');
        $first = $this->lastToken();
        $firstId = $this->tokenId($first);
        $this->mailer->fail();

        $this->requestExpectingFailure('alice@example.com');

        $this->entityManager->clear();
        $old = PasswordResetRawRow::findByToken($this->entityManager, $first);
        self::assertNotNull($old);
        self::assertNull($old->getInvalidatedAt());
        self::assertNull($old->getUsedAt());
        self::assertSame($firstId, $this->resolver->findUsable($first)?->getId());

        // The new link was never delivered: the previous token is the only pending one.
        $pending = $this->pendingTokens();
        self::assertCount(1, $pending);
        self::assertSame($firstId, $pending[0]->getId());
    }

    public function testPreviousLinkStillResetsThePasswordAfterAFailedRequest(): void
    {
        $this->requester->request('alice@example.com');
        $first = $this->lastToken();
        $this->mailer->fail();
        $this->requestExpectingFailure('alice@example.com');
        $this->entityManager->clear();

        /** @var PasswordResetter $resetter */
        $resetter = self::getContainer()->get(PasswordResetter::class);
        $resetter->reset($first, self::NEW_PASSWORD);

        $this->entityManager->clear();
        $alice = $this->entityManager->find(Developer::class, $this->alice->getId());
        self::assertNotNull($alice);
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($alice, self::NEW_PASSWORD));
    }

    public function testFailedRequestSendsNoEmail(): void
    {
        $this->requester->request('alice@example.com');
        self::assertEmailCount(1);
        $this->mailer->fail();

        $this->requestExpectingFailure('alice@example.com');

        self::assertEmailCount(1);
    }

    public function testSuccessfulRequestAfterAFailureInvalidatesThePreviousLink(): void
    {
        $this->requester->request('alice@example.com');
        $first = $this->lastToken();
        $this->mailer->fail();
        $this->requestExpectingFailure('alice@example.com');
        $this->mailer->recover();

        $this->requester->request('alice@example.com');
        $second = $this->lastToken();

        $this->entityManager->clear();
        self::assertNotSame($first, $second);
        self::assertNull($this->resolver->findUsable($first));
        $secondId = $this->tokenId($second);
        self::assertSame($secondId, $this->resolver->findUsable($second)?->getId());
        $pending = $this->pendingTokens();
        self::assertCount(1, $pending);
        self::assertSame($secondId, $pending[0]->getId());
    }

    public function testSuccessfulRequestInvalidatesThePreviousLink(): void
    {
        $this->requester->request('alice@example.com');
        $first = $this->lastToken();

        $this->requester->request('alice@example.com');
        $second = $this->lastToken();

        $this->entityManager->clear();
        $old = PasswordResetRawRow::findByToken($this->entityManager, $first);
        self::assertNotNull($old);
        self::assertNotNull($old->getInvalidatedAt());
        self::assertNull($this->resolver->findUsable($first));
        self::assertNotNull($this->resolver->findUsable($second));
        self::assertEmailCount(2);
    }

    private function requestExpectingFailure(string $email): void
    {
        try {
            $this->requester->request($email);
            self::fail('The mailer failure must reach the caller.');
        } catch (TransportExceptionInterface) {
        }
    }

    private function lastToken(): string
    {
        $messages = self::getMailerMessages();
        self::assertNotEmpty($messages, 'A reset email was expected.');
        $email = end($messages);
        self::assertInstanceOf(\Symfony\Component\Mime\Email::class, $email);

        return PasswordResetRawRow::tokenFrom($email);
    }

    private function tokenId(string $token): int
    {
        $resetToken = PasswordResetRawRow::findByToken($this->entityManager, $token);
        self::assertNotNull($resetToken);

        return (int) $resetToken->getId();
    }

    /**
     * @return list<PasswordResetToken>
     */
    private function pendingTokens(): array
    {
        $this->entityManager->clear();
        $developer = $this->entityManager->find(Developer::class, $this->alice->getId());
        self::assertNotNull($developer);
        /** @var PasswordResetTokenRepository $repository */
        $repository = $this->entityManager->getRepository(PasswordResetToken::class);

        return $repository->findPendingByDeveloper($developer);
    }
}
