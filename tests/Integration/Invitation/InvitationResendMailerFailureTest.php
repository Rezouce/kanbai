<?php

namespace App\Tests\Integration\Invitation;

use App\Entity\Developer;
use App\Entity\Invitation;
use App\Repository\InvitationRepository;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Invitation\InvitationAcceptance;
use App\Service\Invitation\InvitationResolver;
use App\Service\Invitation\InvitationSender;
use App\Tests\Integration\Mailer\FailingMailerTransport;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Email;

/**
 * TASK 133: re-sending an invitation invalidates the previous link only once the new
 * email has been sent. If the mailer fails, the previous link stays usable and the
 * mailer's TransportExceptionInterface reaches the caller of InvitationSender::invite().
 */
final class InvitationResendMailerFailureTest extends KernelTestCase
{
    private InvitationSender $sender;
    private InvitationResolver $resolver;
    private EntityManagerInterface $entityManager;
    private FailingMailerTransport $mailer;
    private Developer $inviter;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->sender = $container->get(InvitationSender::class);
        $this->resolver = $container->get(InvitationResolver::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = $container->get('event_dispatcher');
        $this->mailer = FailingMailerTransport::install($dispatcher);

        /** @var DeveloperRegistration $registration */
        $registration = $container->get(DeveloperRegistration::class);
        $this->inviter = $registration->register('alice@example.com', 'Alice', 'S3cret-password!');
    }

    public function testFailedResendReportsTheMailerError(): void
    {
        $this->sender->invite($this->inviter, 'carol@example.com');
        $this->mailer->fail();

        try {
            $this->sender->invite($this->inviter, 'carol@example.com');
            self::fail('The mailer failure must reach the caller.');
        } catch (TransportExceptionInterface $e) {
            self::assertSame(FailingMailerTransport::ERROR, $e->getMessage());
        }
    }

    public function testFailedResendKeepsThePreviousLinkPending(): void
    {
        $first = $this->sender->invite($this->inviter, 'carol@example.com');
        $this->mailer->fail();

        $this->resendExpectingFailure('carol@example.com');

        $this->entityManager->clear();
        $old = $this->entityManager->find(Invitation::class, $first->invitation->getId());
        self::assertNotNull($old);
        self::assertNull($old->getInvalidatedAt());
        self::assertNull($old->getConsumedAt());
        self::assertTrue($old->isPending());
        self::assertSame($first->invitation->getId(), $this->resolver->findPendingByToken($first->token)?->getId());

        // The new link was never delivered: the previous invitation is the only pending one.
        $pending = $this->pendingInvitations('carol@example.com');
        self::assertCount(1, $pending);
        self::assertSame($first->invitation->getId(), $pending[0]->getId());
    }

    public function testPreviousLinkStillCreatesTheAccountAfterAFailedResend(): void
    {
        $first = $this->sender->invite($this->inviter, 'carol@example.com');
        $this->mailer->fail();
        $this->resendExpectingFailure('carol@example.com');
        $this->entityManager->clear();

        /** @var InvitationAcceptance $acceptance */
        $acceptance = self::getContainer()->get(InvitationAcceptance::class);
        $developer = $acceptance->accept($first->token, 'Carol', 'S3cret-password!');

        self::assertSame('carol@example.com', $developer->getEmail());
    }

    public function testFailedResendSendsNoEmail(): void
    {
        $this->sender->invite($this->inviter, 'carol@example.com');
        self::assertEmailCount(1);
        $this->mailer->fail();

        $this->resendExpectingFailure('carol@example.com');

        self::assertEmailCount(1);
    }

    public function testFailedFirstInvitationLeavesNoPendingInvitation(): void
    {
        $this->mailer->fail();

        $this->resendExpectingFailure('carol@example.com');

        // Nobody received a link: no pending invitation may block or shadow the next attempt.
        self::assertSame([], $this->pendingInvitations('carol@example.com'));
    }

    public function testSuccessfulResendAfterAFailureInvalidatesThePreviousLink(): void
    {
        $first = $this->sender->invite($this->inviter, 'carol@example.com');
        $this->mailer->fail();
        $this->resendExpectingFailure('carol@example.com');
        $this->mailer->recover();

        $second = $this->sender->invite($this->inviter, 'carol@example.com');

        $this->entityManager->clear();
        self::assertNull($this->resolver->findPendingByToken($first->token));
        self::assertSame($second->invitation->getId(), $this->resolver->findPendingByToken($second->token)?->getId());
        $pending = $this->pendingInvitations('carol@example.com');
        self::assertCount(1, $pending);
        self::assertSame($second->invitation->getId(), $pending[0]->getId());

        // Only delivered emails: the failed attempt left a "queued" mailer event with no
        // matching "sent" one, which getMailerMessage() would count as a message.
        self::assertEmailCount(2);
        $sent = array_values(array_filter(self::getMailerEvents(), static fn ($event) => !$event->isQueued()));
        self::assertCount(2, $sent);
        $email = $sent[1]->getMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertStringContainsString('/invitations/'.$second->token, (string) $email->getTextBody().(string) $email->getHtmlBody());
    }

    public function testSuccessfulResendInvalidatesThePreviousLink(): void
    {
        $first = $this->sender->invite($this->inviter, 'carol@example.com');

        $second = $this->sender->invite($this->inviter, 'carol@example.com');

        $this->entityManager->clear();
        $old = $this->entityManager->find(Invitation::class, $first->invitation->getId());
        self::assertNotNull($old);
        self::assertNotNull($old->getInvalidatedAt());
        self::assertFalse($old->isPending());
        self::assertNull($this->resolver->findPendingByToken($first->token));
        self::assertSame($second->invitation->getId(), $this->resolver->findPendingByToken($second->token)?->getId());
        self::assertEmailCount(2);
    }

    private function resendExpectingFailure(string $email): void
    {
        try {
            $this->sender->invite($this->inviter, $email);
            self::fail('The mailer failure must reach the caller.');
        } catch (TransportExceptionInterface) {
        }
    }

    /**
     * @return list<Invitation>
     */
    private function pendingInvitations(string $email): array
    {
        $this->entityManager->clear();
        /** @var InvitationRepository $repository */
        $repository = $this->entityManager->getRepository(Invitation::class);

        return $repository->findPendingByEmail($email);
    }
}
