<?php

namespace App\Tests\Integration\PasswordReset;

use App\Domain\PasswordReset\Exception\InvalidResetTokenException;
use App\Entity\Developer;
use App\Service\Developer\DeveloperRegistration;
use App\Service\PasswordReset\PasswordResetRequester;
use App\Service\PasswordReset\PasswordResetter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * PasswordResetter::reset(string $token, string $plainPassword): void — replaces the
 * developer's password through a usable token (unused, not invalidated, created less than
 * one hour ago) and marks it used; throws InvalidResetTokenException otherwise.
 */
final class PasswordResetterTest extends KernelTestCase
{
    private const string OLD_PASSWORD = 'S3cret-password!';
    private const string NEW_PASSWORD = 'N3w-password-2026!';

    private PasswordResetRequester $requester;
    private PasswordResetter $resetter;
    private EntityManagerInterface $entityManager;
    private UserPasswordHasherInterface $hasher;
    private Developer $alice;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->requester = $container->get(PasswordResetRequester::class);
        $this->resetter = $container->get(PasswordResetter::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->hasher = $container->get(UserPasswordHasherInterface::class);

        /** @var DeveloperRegistration $registration */
        $registration = $container->get(DeveloperRegistration::class);
        $this->alice = $registration->register('alice@example.com', 'Alice', self::OLD_PASSWORD);
    }

    public function testResetReplacesThePasswordWithAHash(): void
    {
        $token = $this->requestToken();

        $this->resetter->reset($token, self::NEW_PASSWORD);

        $alice = $this->reloadAlice();
        self::assertNotSame(self::NEW_PASSWORD, $alice->getPassword());
        self::assertTrue($this->hasher->isPasswordValid($alice, self::NEW_PASSWORD));
        self::assertFalse($this->hasher->isPasswordValid($alice, self::OLD_PASSWORD));
    }

    public function testResetMarksTheTokenUsed(): void
    {
        $token = $this->requestToken();

        $this->resetter->reset($token, self::NEW_PASSWORD);

        $this->entityManager->clear();
        $resetToken = PasswordResetRawRow::findByToken($this->entityManager, $token);
        self::assertNotNull($resetToken);
        self::assertNotNull($resetToken->getUsedAt());
    }

    public function testTokenIsSingleUse(): void
    {
        $token = $this->requestToken();
        $this->resetter->reset($token, self::NEW_PASSWORD);

        try {
            $this->resetter->reset($token, 'Y3t-another-password!');
            self::fail('An InvalidResetTokenException was expected.');
        } catch (InvalidResetTokenException) {
        }

        self::assertTrue($this->hasher->isPasswordValid($this->reloadAlice(), self::NEW_PASSWORD));
    }

    public function testUnknownTokenIsRefused(): void
    {
        $this->requestToken();

        $this->expectException(InvalidResetTokenException::class);

        $this->resetter->reset('unknown-token-0123456789abcdefghijklmnopqrstu', self::NEW_PASSWORD);
    }

    public function testEmptyTokenIsRefused(): void
    {
        $this->requestToken();

        $this->expectException(InvalidResetTokenException::class);

        $this->resetter->reset('', self::NEW_PASSWORD);
    }

    public function testTokenHashIsNotAcceptedAsAToken(): void
    {
        $token = $this->requestToken();

        $this->expectException(InvalidResetTokenException::class);

        $this->resetter->reset(hash('sha256', $token), self::NEW_PASSWORD);
    }

    public function testInvalidatedTokenIsRefused(): void
    {
        $first = $this->requestToken();
        $this->requestToken();

        $this->assertRefusedAndPasswordUnchanged($first);
    }

    public function testLatestTokenStillWorksAfterAnInvalidation(): void
    {
        $this->requestToken();
        $second = $this->requestToken();

        $this->resetter->reset($second, self::NEW_PASSWORD);

        self::assertTrue($this->hasher->isPasswordValid($this->reloadAlice(), self::NEW_PASSWORD));
    }

    public function testTokenOlderThanOneHourIsRefused(): void
    {
        $token = $this->requestToken();
        $this->ageToken($token, 61);

        $this->assertRefusedAndPasswordUnchanged($token);
    }

    public function testTokenYoungerThanOneHourIsAccepted(): void
    {
        $token = $this->requestToken();
        $this->ageToken($token, 59);

        $this->resetter->reset($token, self::NEW_PASSWORD);

        self::assertTrue($this->hasher->isPasswordValid($this->reloadAlice(), self::NEW_PASSWORD));
    }

    public function testInvalidResetTokenExceptionIsADomainException(): void
    {
        self::assertTrue(is_subclass_of(InvalidResetTokenException::class, \DomainException::class));
    }

    private function assertRefusedAndPasswordUnchanged(string $token): void
    {
        try {
            $this->resetter->reset($token, self::NEW_PASSWORD);
            self::fail('An InvalidResetTokenException was expected.');
        } catch (InvalidResetTokenException) {
        }

        $alice = $this->reloadAlice();
        self::assertTrue($this->hasher->isPasswordValid($alice, self::OLD_PASSWORD));
        self::assertFalse($this->hasher->isPasswordValid($alice, self::NEW_PASSWORD));
    }

    private function requestToken(): string
    {
        $this->requester->request('alice@example.com');

        $messages = self::getMailerMessages();
        self::assertNotEmpty($messages, 'A reset email was expected.');
        $email = end($messages);
        self::assertInstanceOf(Email::class, $email);

        return PasswordResetRawRow::tokenFrom($email);
    }

    private function ageToken(string $token, int $minutes): void
    {
        $resetToken = PasswordResetRawRow::findByToken($this->entityManager, $token);
        self::assertNotNull($resetToken);

        PasswordResetRawRow::ageBy($this->entityManager, (int) $resetToken->getId(), $minutes);
    }

    private function reloadAlice(): Developer
    {
        $this->entityManager->clear();
        $alice = $this->entityManager->find(Developer::class, $this->alice->getId());
        self::assertNotNull($alice);

        return $alice;
    }
}
