<?php

namespace App\Tests\Unit\Developer;

use App\Entity\Developer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class DeveloperTest extends TestCase
{
    public function testImplementsSecurityUserInterfaces(): void
    {
        $developer = new Developer('alice@example.com', 'Alice');

        self::assertInstanceOf(UserInterface::class, $developer);
        self::assertInstanceOf(PasswordAuthenticatedUserInterface::class, $developer);
    }

    public function testConstructorSetsEmailAndName(): void
    {
        $developer = new Developer('alice@example.com', 'Alice');

        self::assertNull($developer->getId());
        self::assertSame('alice@example.com', $developer->getEmail());
        self::assertSame('Alice', $developer->getName());
    }

    public function testEmailIsNormalizedToTrimmedLowercase(): void
    {
        $developer = new Developer('  Alice.Martin@Example.COM ', 'Alice');

        self::assertSame('alice.martin@example.com', $developer->getEmail());
    }

    public function testUserIdentifierIsTheEmail(): void
    {
        $developer = new Developer('alice@example.com', 'Alice');

        self::assertSame('alice@example.com', $developer->getUserIdentifier());
    }

    public function testRolesContainRoleUser(): void
    {
        $developer = new Developer('alice@example.com', 'Alice');

        self::assertContains('ROLE_USER', $developer->getRoles());
    }

    public function testEmailCannotBeModifiedAfterCreation(): void
    {
        $reflection = new \ReflectionClass(Developer::class);

        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            self::assertDoesNotMatchRegularExpression(
                '/^(set|change|update|modify|rename)Email$/i',
                $method->getName(),
                'Developer must not expose a method to modify its email.',
            );
        }

        self::assertTrue($reflection->hasProperty('email'));
        $property = $reflection->getProperty('email');
        self::assertFalse(
            $property->isPublic() && !$property->isReadOnly(),
            'The email property must not be publicly writable.',
        );
    }

    public function testNameCanBeChanged(): void
    {
        $developer = new Developer('alice@example.com', 'Alice');

        $developer->setName('Alice Martin');

        self::assertSame('Alice Martin', $developer->getName());
    }

    public function testHashedPasswordIsStored(): void
    {
        $developer = new Developer('alice@example.com', 'Alice');

        $developer->setPassword('$2y$04$somehashedvalue');

        self::assertSame('$2y$04$somehashedvalue', $developer->getPassword());
    }

    public function testAvatarIsNullByDefaultAndCanBeReplaced(): void
    {
        $developer = new Developer('alice@example.com', 'Alice');
        self::assertNull($developer->getAvatar());

        $developer->setAvatar('avatars/first.png');
        self::assertSame('avatars/first.png', $developer->getAvatar());

        $developer->setAvatar('avatars/second.png');
        self::assertSame('avatars/second.png', $developer->getAvatar());

        $developer->setAvatar(null);
        self::assertNull($developer->getAvatar());
    }

    public function testDeveloperIsActiveByDefault(): void
    {
        $developer = new Developer('alice@example.com', 'Alice');

        self::assertTrue($developer->isActive());
    }

    public function testDeveloperCanBeDeactivatedAndReactivated(): void
    {
        $developer = new Developer('alice@example.com', 'Alice');

        $developer->deactivate();
        self::assertFalse($developer->isActive());

        $developer->activate();
        self::assertTrue($developer->isActive());
    }

    public function testTimestampsAreSetAtCreationInUtc(): void
    {
        $before = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $developer = new Developer('alice@example.com', 'Alice');
        $after = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $createdAt = $developer->getCreatedAt();
        $updatedAt = $developer->getUpdatedAt();

        self::assertInstanceOf(\DateTimeImmutable::class, $createdAt);
        self::assertInstanceOf(\DateTimeImmutable::class, $updatedAt);
        self::assertSame('UTC', $createdAt->getTimezone()->getName());
        self::assertSame('UTC', $updatedAt->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $createdAt);
        self::assertLessThanOrEqual($after, $createdAt);
        self::assertGreaterThanOrEqual($createdAt, $updatedAt);
    }
}
