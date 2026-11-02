<?php

namespace App\Tests\Integration\PasswordReset;

use App\Entity\Developer;
use App\Entity\PasswordResetToken;
use App\Service\Developer\DeveloperRegistration;
use App\Service\PasswordReset\PasswordResetRequester;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mime\Email;

/**
 * PasswordResetRequester::request(string $email): void — issues a single-use reset link
 * by email to the active developer with that (normalized) email; silently does nothing
 * for an unknown or deactivated account.
 */
final class PasswordResetRequesterTest extends KernelTestCase
{
    private PasswordResetRequester $requester;
    private EntityManagerInterface $entityManager;
    private Developer $alice;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->requester = $container->get(PasswordResetRequester::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->alice = $this->register('alice@example.com', 'Alice');
    }

    public function testRequestSendsTheResetLinkToTheDeveloper(): void
    {
        $this->requester->request('alice@example.com');

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertEmailAddressContains($email, 'To', 'alice@example.com');
        // Asserts the link "<DEFAULT_URI>/reset-password/<token>" in both text and HTML bodies.
        PasswordResetRawRow::tokenFrom($email);
    }

    public function testRequestPersistsAnUnusedTokenForTheDeveloper(): void
    {
        $before = new \DateTimeImmutable();
        $this->requester->request('alice@example.com');
        $after = new \DateTimeImmutable();
        $token = $this->lastToken();

        $this->entityManager->clear();
        $resetToken = PasswordResetRawRow::findByToken($this->entityManager, $token);

        self::assertInstanceOf(PasswordResetToken::class, $resetToken);
        self::assertIsInt($resetToken->getId());
        self::assertSame($this->alice->getId(), $resetToken->getDeveloper()->getId());
        self::assertSame(hash('sha256', $token), $resetToken->getTokenHash());
        self::assertGreaterThanOrEqual($before->getTimestamp(), $resetToken->getCreatedAt()->getTimestamp());
        self::assertLessThanOrEqual($after->getTimestamp(), $resetToken->getCreatedAt()->getTimestamp());
        self::assertNull($resetToken->getUsedAt());
        self::assertNull($resetToken->getInvalidatedAt());
    }

    public function testEmailIsNormalizedBeforeTheLookup(): void
    {
        $this->requester->request('  ALICE@Example.COM ');

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertEmailAddressContains($email, 'To', 'alice@example.com');
    }

    public function testTokenIsLongAndUrlSafe(): void
    {
        $this->requester->request('alice@example.com');

        // >= 256 bits of randomness: 43+ chars in base64url.
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43,}$/', $this->lastToken());
    }

    public function testTokenIsNeverStoredInClear(): void
    {
        $this->requester->request('alice@example.com');
        $token = $this->lastToken();
        $resetToken = PasswordResetRawRow::findByToken($this->entityManager, $token);
        self::assertNotNull($resetToken);

        $row = PasswordResetRawRow::fetch($this->entityManager, (int) $resetToken->getId());

        self::assertContains(hash('sha256', $token), $row);
        foreach ($row as $column => $value) {
            self::assertStringNotContainsString(
                $token,
                (string) $value,
                \sprintf('Column "%s" must not contain the clear reset token.', $column),
            );
        }
    }

    public function testEachRequestGetsADifferentToken(): void
    {
        $tokens = [];
        for ($i = 0; $i < 3; ++$i) {
            $this->requester->request('alice@example.com');
            $tokens[] = $this->lastToken();
        }

        self::assertCount(3, array_unique($tokens));
        self::assertSame(3, PasswordResetRawRow::count($this->entityManager));
    }

    public function testUnknownEmailSendsNothingAndStoresNothing(): void
    {
        $this->requester->request('nobody@example.com');

        self::assertEmailCount(0);
        self::assertSame(0, PasswordResetRawRow::count($this->entityManager));
    }

    public function testDeactivatedDeveloperGetsNoEmailAndNoToken(): void
    {
        $bob = $this->register('bob@example.com', 'Bob');
        $bob->deactivate();
        $this->entityManager->flush();

        $this->requester->request('bob@example.com');

        self::assertEmailCount(0);
        self::assertSame(0, PasswordResetRawRow::count($this->entityManager));
    }

    public function testNewRequestInvalidatesThePreviousUnusedToken(): void
    {
        $this->requester->request('alice@example.com');
        $first = $this->lastToken();

        $this->requester->request('alice@example.com');
        $second = $this->lastToken();

        $this->entityManager->clear();
        $old = PasswordResetRawRow::findByToken($this->entityManager, $first);
        $new = PasswordResetRawRow::findByToken($this->entityManager, $second);

        self::assertNotNull($old);
        self::assertNotNull($old->getInvalidatedAt());
        self::assertNull($old->getUsedAt());
        self::assertNotNull($new);
        self::assertNull($new->getInvalidatedAt());
        self::assertNull($new->getUsedAt());
    }

    public function testNewRequestLeavesOtherDevelopersTokensUntouched(): void
    {
        $this->register('bob@example.com', 'Bob');
        $this->requester->request('bob@example.com');
        $bobToken = $this->lastToken();

        $this->requester->request('alice@example.com');
        $this->requester->request('alice@example.com');

        $this->entityManager->clear();
        $bobReset = PasswordResetRawRow::findByToken($this->entityManager, $bobToken);
        self::assertNotNull($bobReset);
        self::assertNull($bobReset->getInvalidatedAt());
    }

    public function testTokensAreDeletedWithTheirDeveloper(): void
    {
        $carol = $this->register('carol@example.com', 'Carol');
        $this->requester->request('carol@example.com');
        self::assertSame(1, PasswordResetRawRow::count($this->entityManager));

        $metadata = $this->entityManager->getClassMetadata(Developer::class);
        $this->entityManager->getConnection()->createQueryBuilder()
            ->delete($metadata->getTableName())
            ->where($metadata->getColumnName('id').' = :id')
            ->setParameter('id', $carol->getId())
            ->executeStatement();

        self::assertSame(0, PasswordResetRawRow::count($this->entityManager));
    }

    private function register(string $email, string $name): Developer
    {
        /** @var DeveloperRegistration $registration */
        $registration = self::getContainer()->get(DeveloperRegistration::class);

        return $registration->register($email, $name, 'S3cret-password!');
    }

    private function lastToken(): string
    {
        $messages = self::getMailerMessages();
        self::assertNotEmpty($messages, 'A reset email was expected.');
        $email = end($messages);
        self::assertInstanceOf(Email::class, $email);

        return PasswordResetRawRow::tokenFrom($email);
    }
}
