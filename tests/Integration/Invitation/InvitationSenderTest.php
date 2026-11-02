<?php

namespace App\Tests\Integration\Invitation;

use App\Domain\Invitation\Exception\EmailAlreadyRegisteredException;
use App\Entity\Developer;
use App\Entity\Invitation;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Invitation\InvitationResolver;
use App\Service\Invitation\InvitationSender;
use App\Service\Invitation\IssuedInvitation;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mime\Email;

final class InvitationSenderTest extends KernelTestCase
{
    private InvitationSender $sender;
    private InvitationResolver $resolver;
    private EntityManagerInterface $entityManager;
    private Developer $inviter;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->sender = $container->get(InvitationSender::class);
        $this->resolver = $container->get(InvitationResolver::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);

        /** @var DeveloperRegistration $registration */
        $registration = $container->get(DeveloperRegistration::class);
        $this->inviter = $registration->register('alice@example.com', 'Alice', 'S3cret-password!');
    }

    public function testInvitePersistsAPendingInvitation(): void
    {
        $before = new \DateTimeImmutable();
        $issued = $this->sender->invite($this->inviter, 'carol@example.com');
        $after = new \DateTimeImmutable();

        self::assertInstanceOf(IssuedInvitation::class, $issued);
        $invitation = $issued->invitation;
        self::assertIsInt($invitation->getId());
        self::assertSame('carol@example.com', $invitation->getEmail());
        self::assertSame($this->inviter->getId(), $invitation->getInvitedBy()->getId());
        self::assertGreaterThanOrEqual($before->getTimestamp(), $invitation->getCreatedAt()->getTimestamp());
        self::assertLessThanOrEqual($after->getTimestamp(), $invitation->getCreatedAt()->getTimestamp());
        self::assertNull($invitation->getConsumedAt());
        self::assertNull($invitation->getInvalidatedAt());
        self::assertTrue($invitation->isPending());

        $id = $invitation->getId();
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Invitation::class, $id);

        self::assertNotNull($reloaded);
        self::assertSame('carol@example.com', $reloaded->getEmail());
        self::assertSame($this->inviter->getId(), $reloaded->getInvitedBy()->getId());
        self::assertTrue($reloaded->isPending());
    }

    public function testInviteNormalizesTheEmail(): void
    {
        $issued = $this->sender->invite($this->inviter, '  Carol@Example.COM ');

        self::assertSame('carol@example.com', $issued->invitation->getEmail());

        $this->entityManager->clear();
        self::assertSame(1, $this->entityManager->getRepository(Invitation::class)->count(['email' => 'carol@example.com']));
    }

    public function testTokenIsLongAndUrlSafe(): void
    {
        $issued = $this->sender->invite($this->inviter, 'carol@example.com');

        // >= 256 bits of randomness: 43+ chars in base64url.
        self::assertGreaterThanOrEqual(43, \strlen($issued->token));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $issued->token);
    }

    public function testTokenIsStoredAsSha256Hash(): void
    {
        $issued = $this->sender->invite($this->inviter, 'carol@example.com');

        self::assertSame(hash('sha256', $issued->token), $issued->invitation->getTokenHash());
    }

    public function testTokenIsNeverStoredInClear(): void
    {
        $issued = $this->sender->invite($this->inviter, 'carol@example.com');

        $row = InvitationRawRow::fetch($this->entityManager, $issued->invitation->getId());

        self::assertContains(hash('sha256', $issued->token), $row);
        foreach ($row as $column => $value) {
            self::assertStringNotContainsString(
                $issued->token,
                (string) $value,
                \sprintf('Column "%s" must not contain the clear invitation token.', $column),
            );
        }
    }

    public function testEachInvitationGetsADifferentToken(): void
    {
        $tokens = [];
        $hashes = [];
        foreach (['carol', 'dave', 'erin', 'frank', 'grace'] as $name) {
            $issued = $this->sender->invite($this->inviter, $name.'@example.com');
            $tokens[] = $issued->token;
            $hashes[] = $issued->invitation->getTokenHash();
        }

        self::assertCount(5, array_unique($tokens));
        self::assertCount(5, array_unique($hashes));
    }

    public function testInviteSendsTheAccountCreationLinkToTheInvitee(): void
    {
        $issued = $this->sender->invite($this->inviter, 'Carol@Example.com');

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertEmailAddressContains($email, 'To', 'carol@example.com');
        self::assertStringContainsString(
            self::defaultUri().'/invitations/'.$issued->token,
            self::bodyOf($email),
        );
    }

    public function testEmailOfAnExistingDeveloperIsRefused(): void
    {
        $this->expectException(EmailAlreadyRegisteredException::class);

        $this->sender->invite($this->inviter, 'alice@example.com');
    }

    public function testEmailOfAnExistingDeveloperIsRefusedCaseInsensitively(): void
    {
        $this->expectException(EmailAlreadyRegisteredException::class);

        $this->sender->invite($this->inviter, ' ALICE@Example.com ');
    }

    public function testEmailOfADeactivatedDeveloperIsRefused(): void
    {
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);
        $bob = $registration->register('bob@example.com', 'Bob', 'S3cret-password!');
        $bob->deactivate();
        $this->entityManager->flush();

        $this->expectException(EmailAlreadyRegisteredException::class);

        $this->sender->invite($this->inviter, 'bob@example.com');
    }

    public function testRefusalCreatesNoInvitationAndSendsNoEmail(): void
    {
        try {
            $this->sender->invite($this->inviter, 'alice@example.com');
            self::fail('An EmailAlreadyRegisteredException was expected.');
        } catch (EmailAlreadyRegisteredException) {
        }

        $this->entityManager->clear();
        self::assertSame(0, $this->entityManager->getRepository(Invitation::class)->count([]));
        self::assertEmailCount(0);
    }

    public function testEmailAlreadyRegisteredExceptionIsADomainException(): void
    {
        self::assertTrue(is_subclass_of(EmailAlreadyRegisteredException::class, \DomainException::class));
    }

    public function testReInvitingInvalidatesThePreviousPendingInvitation(): void
    {
        $first = $this->sender->invite($this->inviter, 'carol@example.com');
        $firstId = $first->invitation->getId();

        $second = $this->sender->invite($this->inviter, ' CAROL@example.com');

        self::assertNotSame($firstId, $second->invitation->getId());
        self::assertNotSame($first->token, $second->token);
        self::assertTrue($second->invitation->isPending());

        $this->entityManager->clear();
        $oldReloaded = $this->entityManager->find(Invitation::class, $firstId);
        self::assertNotNull($oldReloaded);
        self::assertNotNull($oldReloaded->getInvalidatedAt());
        self::assertNull($oldReloaded->getConsumedAt());
        self::assertFalse($oldReloaded->isPending());

        self::assertNull($this->resolver->findPendingByToken($first->token));
        self::assertSame($second->invitation->getId(), $this->resolver->findPendingByToken($second->token)?->getId());
    }

    public function testReInvitingSendsANewEmailWithTheNewLink(): void
    {
        $first = $this->sender->invite($this->inviter, 'carol@example.com');
        $second = $this->sender->invite($this->inviter, 'carol@example.com');

        self::assertEmailCount(2);
        $email = self::getMailerMessage(1);
        self::assertInstanceOf(Email::class, $email);
        self::assertEmailAddressContains($email, 'To', 'carol@example.com');
        self::assertStringContainsString(self::defaultUri().'/invitations/'.$second->token, self::bodyOf($email));
        self::assertStringNotContainsString($first->token, self::bodyOf($email));
    }

    public function testReInvitingLeavesOtherEmailsInvitationsPending(): void
    {
        $dave = $this->sender->invite($this->inviter, 'dave@example.com');

        $this->sender->invite($this->inviter, 'carol@example.com');
        $this->sender->invite($this->inviter, 'carol@example.com');

        $this->entityManager->clear();
        self::assertSame($dave->invitation->getId(), $this->resolver->findPendingByToken($dave->token)?->getId());
    }

    private static function defaultUri(): string
    {
        $uri = $_SERVER['DEFAULT_URI'] ?? $_ENV['DEFAULT_URI'] ?? getenv('DEFAULT_URI');
        self::assertIsString($uri);
        self::assertNotSame('', $uri);

        return rtrim($uri, '/');
    }

    private static function bodyOf(Email $email): string
    {
        return (string) $email->getTextBody().(string) $email->getHtmlBody();
    }
}
