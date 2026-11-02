<?php

namespace App\Tests\Integration\Developer;

use App\Entity\Developer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DeveloperPersistenceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function persistDeveloper(string $email, string $name = 'Alice'): Developer
    {
        $developer = new Developer($email, $name);
        $developer->setPassword('$2y$04$notarealhashbutnotclearpasswordeither');
        $this->entityManager->persist($developer);
        $this->entityManager->flush();

        return $developer;
    }

    public function testIdIsGeneratedOnPersist(): void
    {
        $developer = $this->persistDeveloper('alice@example.com');

        self::assertIsInt($developer->getId());
        self::assertGreaterThan(0, $developer->getId());
    }

    public function testDatabaseEnforcesEmailUniqueness(): void
    {
        $this->persistDeveloper('alice@example.com');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->persistDeveloper('alice@example.com', 'Another Alice');
    }

    public function testDatabaseEnforcesEmailUniquenessCaseInsensitively(): void
    {
        $this->persistDeveloper('alice@example.com');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->persistDeveloper('ALICE@example.com', 'Another Alice');
    }

    public function testEmailIsPreservedAfterReload(): void
    {
        $developer = $this->persistDeveloper('alice@example.com');
        $id = $developer->getId();

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Developer::class, $id);

        self::assertNotNull($reloaded);
        self::assertSame('alice@example.com', $reloaded->getEmail());
    }

    public function testActiveStatusIsPersisted(): void
    {
        $developer = $this->persistDeveloper('alice@example.com');
        $id = $developer->getId();

        $developer->deactivate();
        $this->entityManager->flush();
        $this->entityManager->clear();

        $reloaded = $this->entityManager->find(Developer::class, $id);
        self::assertNotNull($reloaded);
        self::assertFalse($reloaded->isActive());

        $reloaded->activate();
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertTrue($this->entityManager->find(Developer::class, $id)?->isActive());
    }

    public function testReplacingTheAvatarIsVisibleWhenTheDeveloperIsLoadedAgain(): void
    {
        $developer = $this->persistDeveloper('alice@example.com');
        $developer->setAvatar('avatars/first.png');
        $this->entityManager->flush();
        $id = $developer->getId();

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Developer::class, $id);
        self::assertNotNull($reloaded);
        self::assertSame('avatars/first.png', $reloaded->getAvatar());

        $reloaded->setAvatar('avatars/second.png');
        $this->entityManager->flush();
        $this->entityManager->clear();

        // Anything referencing the developer (e.g. history entries) resolves the current avatar.
        $reference = $this->entityManager->getReference(Developer::class, $id);
        self::assertSame('avatars/second.png', $reference->getAvatar());
    }

    public function testTimestampsArePersistedAndUpdatedAtChangesOnUpdate(): void
    {
        $developer = $this->persistDeveloper('alice@example.com');
        $id = $developer->getId();
        $createdAt = $developer->getCreatedAt();
        $initialUpdatedAt = $developer->getUpdatedAt();

        // Datetime columns may be stored with second precision.
        sleep(1);

        $developer->setName('Alice Martin');
        $this->entityManager->flush();
        $this->entityManager->clear();

        $reloaded = $this->entityManager->find(Developer::class, $id);
        self::assertNotNull($reloaded);
        self::assertSame('Alice Martin', $reloaded->getName());
        self::assertSame($createdAt->getTimestamp(), $reloaded->getCreatedAt()->getTimestamp());
        self::assertGreaterThan($initialUpdatedAt->getTimestamp(), $reloaded->getUpdatedAt()->getTimestamp());
        self::assertGreaterThanOrEqual($reloaded->getCreatedAt(), $reloaded->getUpdatedAt());
    }
}
