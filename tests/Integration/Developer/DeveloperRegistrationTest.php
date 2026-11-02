<?php

namespace App\Tests\Integration\Developer;

use App\Domain\Developer\Exception\DuplicateEmailException;
use App\Entity\Developer;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class DeveloperRegistrationTest extends KernelTestCase
{
    private DeveloperRegistration $registration;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->registration = $container->get(DeveloperRegistration::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
    }

    public function testRegisterPersistsAnActiveDeveloperWithAnId(): void
    {
        $developer = $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');

        self::assertIsInt($developer->getId());
        self::assertSame('alice@example.com', $developer->getEmail());
        self::assertSame('Alice', $developer->getName());
        self::assertTrue($developer->isActive());
        self::assertNull($developer->getAvatar());

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Developer::class, $developer->getId());

        self::assertNotNull($reloaded);
        self::assertSame('alice@example.com', $reloaded->getEmail());
        self::assertSame('Alice', $reloaded->getName());
        self::assertTrue($reloaded->isActive());
    }

    public function testEachDeveloperGetsADistinctId(): void
    {
        $alice = $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');
        $bob = $this->registration->register('bob@example.com', 'Bob', 'S3cret-password!');

        self::assertNotSame($alice->getId(), $bob->getId());
    }

    public function testRegisterStoresTheAvatarReference(): void
    {
        $developer = $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!', 'avatars/alice.png');

        self::assertSame('avatars/alice.png', $developer->getAvatar());
    }

    public function testRegisterNormalizesTheEmail(): void
    {
        $developer = $this->registration->register('  Alice@Example.COM ', 'Alice', 'S3cret-password!');

        self::assertSame('alice@example.com', $developer->getEmail());
    }

    public function testPasswordIsHashedAndNeverStoredInClear(): void
    {
        $plainPassword = 'S3cret-password!';
        $developer = $this->registration->register('alice@example.com', 'Alice', $plainPassword);

        self::assertNotNull($developer->getPassword());
        self::assertNotSame($plainPassword, $developer->getPassword());
        self::assertStringNotContainsString($plainPassword, $developer->getPassword());

        /** @var UserPasswordHasherInterface $hasher */
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($developer, $plainPassword));
        self::assertFalse($hasher->isPasswordValid($developer, 'wrong-password'));

        $row = DeveloperRawRow::fetch($this->entityManager, $developer);
        foreach ($row as $column => $value) {
            self::assertStringNotContainsString(
                $plainPassword,
                (string) $value,
                \sprintf('Column "%s" must not contain the clear password.', $column),
            );
        }
    }

    public function testRegisterGeneratesAnMcpToken(): void
    {
        $developer = $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');

        /** @var McpTokenManager $tokens */
        $tokens = self::getContainer()->get(McpTokenManager::class);

        $token = $tokens->reveal($developer);
        self::assertNotSame('', $token);
        self::assertSame($developer->getId(), $tokens->findActiveDeveloperByToken($token)?->getId());
    }

    public function testDuplicateEmailIsRejected(): void
    {
        $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');

        $this->expectException(DuplicateEmailException::class);

        $this->registration->register('alice@example.com', 'Another Alice', 'Other-password!');
    }

    public function testDuplicateEmailIsRejectedCaseInsensitively(): void
    {
        $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');

        $this->expectException(DuplicateEmailException::class);

        $this->registration->register(' ALICE@Example.com', 'Another Alice', 'Other-password!');
    }

    public function testDuplicateEmailDoesNotCreateASecondAccount(): void
    {
        $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');

        try {
            $this->registration->register('Alice@example.com', 'Another Alice', 'Other-password!');
            self::fail('A DuplicateEmailException was expected.');
        } catch (DuplicateEmailException) {
        }

        $this->entityManager->clear();
        self::assertSame(1, $this->entityManager->getRepository(Developer::class)->count(['email' => 'alice@example.com']));
    }

    public function testDuplicateEmailExceptionIsADomainException(): void
    {
        self::assertTrue(is_subclass_of(DuplicateEmailException::class, \DomainException::class));
    }

    public function testInvalidEmailIsRejected(): void
    {
        $this->expectException(ValidationFailedException::class);

        $this->registration->register('not-an-email', 'Alice', 'S3cret-password!');
    }

    public function testBlankNameIsRejected(): void
    {
        $this->expectException(ValidationFailedException::class);

        $this->registration->register('alice@example.com', '', 'S3cret-password!');
    }
}
