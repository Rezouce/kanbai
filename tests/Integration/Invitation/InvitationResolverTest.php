<?php

namespace App\Tests\Integration\Invitation;

use App\Entity\Developer;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Invitation\InvitationResolver;
use App\Service\Invitation\InvitationSender;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class InvitationResolverTest extends KernelTestCase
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

    public function testPendingInvitationIsFoundByItsToken(): void
    {
        $issued = $this->sender->invite($this->inviter, 'carol@example.com');
        $this->entityManager->clear();

        $found = $this->resolver->findPendingByToken($issued->token);

        self::assertNotNull($found);
        self::assertSame($issued->invitation->getId(), $found->getId());
        self::assertSame('carol@example.com', $found->getEmail());
        self::assertTrue($found->isPending());
    }

    public function testUnknownTokenResolvesToNull(): void
    {
        $this->sender->invite($this->inviter, 'carol@example.com');

        self::assertNull($this->resolver->findPendingByToken('unknown-token-0123456789abcdefghijklmnopqrstu'));
    }

    public function testEmptyTokenResolvesToNull(): void
    {
        $this->sender->invite($this->inviter, 'carol@example.com');

        self::assertNull($this->resolver->findPendingByToken(''));
    }

    public function testTokenHashIsNotAcceptedAsAToken(): void
    {
        $issued = $this->sender->invite($this->inviter, 'carol@example.com');

        self::assertNull($this->resolver->findPendingByToken($issued->invitation->getTokenHash()));
    }

    public function testInvalidatedInvitationResolvesToNull(): void
    {
        $first = $this->sender->invite($this->inviter, 'carol@example.com');
        $this->sender->invite($this->inviter, 'carol@example.com');
        $this->entityManager->clear();

        self::assertNull($this->resolver->findPendingByToken($first->token));
    }

    public function testConsumedInvitationResolvesToNull(): void
    {
        $issued = $this->sender->invite($this->inviter, 'carol@example.com');

        InvitationRawRow::setDate($this->entityManager, $issued->invitation->getId(), 'consumedAt', '2026-01-01 12:00:00+00');

        self::assertNull($this->resolver->findPendingByToken($issued->token));
    }

    public function testInvitationNeverExpires(): void
    {
        $issued = $this->sender->invite($this->inviter, 'carol@example.com');

        InvitationRawRow::setDate($this->entityManager, $issued->invitation->getId(), 'createdAt', '2000-01-01 00:00:00+00');

        $found = $this->resolver->findPendingByToken($issued->token);

        self::assertNotNull($found);
        self::assertSame($issued->invitation->getId(), $found->getId());
        self::assertSame('2000-01-01', $found->getCreatedAt()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'));
        self::assertTrue($found->isPending());
    }
}
