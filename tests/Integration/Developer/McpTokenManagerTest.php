<?php

namespace App\Tests\Integration\Developer;

use App\Entity\Developer;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class McpTokenManagerTest extends KernelTestCase
{
    private DeveloperRegistration $registration;
    private McpTokenManager $tokens;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->registration = $container->get(DeveloperRegistration::class);
        $this->tokens = $container->get(McpTokenManager::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
    }

    public function testTokenIsLongAndUrlSafe(): void
    {
        $developer = $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');

        $token = $this->tokens->reveal($developer);

        // >= 256 bits of randomness: 43+ chars in base64url, 64 in hex.
        self::assertGreaterThanOrEqual(43, \strlen($token));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $token);
    }

    public function testEachDeveloperGetsADifferentToken(): void
    {
        $revealed = [];
        foreach (['alice', 'bob', 'carol', 'dave', 'erin'] as $name) {
            $developer = $this->registration->register($name.'@example.com', ucfirst($name), 'S3cret-password!');
            $revealed[] = $this->tokens->reveal($developer);
        }

        self::assertCount(5, array_unique($revealed));
    }

    public function testTokenIsStoredAsSha256HashForLookup(): void
    {
        $developer = $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');

        $token = $this->tokens->reveal($developer);

        self::assertSame(hash('sha256', $token), $developer->getMcpTokenHash());
    }

    public function testTokenIsNeverStoredInClear(): void
    {
        $developer = $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');
        $token = $this->tokens->reveal($developer);

        $row = DeveloperRawRow::fetch($this->entityManager, $developer);

        foreach ($row as $column => $value) {
            self::assertStringNotContainsString(
                $token,
                (string) $value,
                \sprintf('Column "%s" must not contain the clear MCP token.', $column),
            );
        }
    }

    public function testTokenCanBeRevealedByItsOwnerAfterReload(): void
    {
        $developer = $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');
        $token = $this->tokens->reveal($developer);
        $id = $developer->getId();

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Developer::class, $id);

        self::assertNotNull($reloaded);
        self::assertSame($token, $this->tokens->reveal($reloaded));
    }

    public function testRevealIsStable(): void
    {
        $developer = $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');

        self::assertSame($this->tokens->reveal($developer), $this->tokens->reveal($developer));
    }

    public function testDeveloperCanBeFoundByToken(): void
    {
        $alice = $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');
        $bob = $this->registration->register('bob@example.com', 'Bob', 'S3cret-password!');
        $aliceToken = $this->tokens->reveal($alice);
        $bobToken = $this->tokens->reveal($bob);

        $this->entityManager->clear();

        self::assertSame($alice->getId(), $this->tokens->findActiveDeveloperByToken($aliceToken)?->getId());
        self::assertSame($bob->getId(), $this->tokens->findActiveDeveloperByToken($bobToken)?->getId());
    }

    public function testUnknownTokenFindsNobody(): void
    {
        $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');

        self::assertNull($this->tokens->findActiveDeveloperByToken(bin2hex(random_bytes(32))));
        self::assertNull($this->tokens->findActiveDeveloperByToken(''));
    }

    public function testTokenHashIsNotAcceptedAsAToken(): void
    {
        $developer = $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');

        self::assertNull($this->tokens->findActiveDeveloperByToken((string) $developer->getMcpTokenHash()));
    }

    public function testDeactivatedDeveloperTokenIsRefusedAndReactivationRestoresIt(): void
    {
        $developer = $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');
        $token = $this->tokens->reveal($developer);

        $developer->deactivate();
        $this->entityManager->flush();

        self::assertNull($this->tokens->findActiveDeveloperByToken($token));

        $developer->activate();
        $this->entityManager->flush();

        self::assertSame($developer->getId(), $this->tokens->findActiveDeveloperByToken($token)?->getId());
        self::assertSame($token, $this->tokens->reveal($developer));
    }
}
