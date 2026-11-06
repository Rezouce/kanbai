<?php

namespace App\Tests\Integration\Developer;

use App\Entity\Developer;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * TASK 078: `app:mcp-tokens:regenerate` gives every developer a new MCP token, encrypted with
 * the current MCP_TOKEN_ENCRYPTION_KEY (procedure after rotating the key, docs/deployment.md).
 *
 * Contract:
 * - every developer gets a new token, deactivated accounts and accounts without a token included;
 * - the new token is persisted (readable after clearing the EntityManager) and can be revealed;
 * - the previous tokens are no longer accepted;
 * - the command succeeds and displays the number of regenerated tokens.
 */
final class RegenerateMcpTokensCommandTest extends KernelTestCase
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

    public function testEveryDeveloperGetsANewTokenAndOldTokensAreRefused(): void
    {
        $alice = $this->registration->register('alice@example.com', 'Alice', 'S3cret-password!');
        $bob = $this->registration->register('bob@example.com', 'Bob', 'S3cret-password!');
        $bob->deactivate();

        $carol = new Developer('carol@example.com', 'Carol');
        $carol->setPassword('not-a-real-hash');
        $this->entityManager->persist($carol);
        $this->entityManager->flush();
        self::assertNull($carol->getMcpTokenHash(), 'Precondition: Carol has no MCP token.');

        $oldTokens = [
            'alice' => $this->tokens->reveal($alice),
            'bob' => $this->tokens->reveal($bob),
        ];
        $ids = ['alice' => $alice->getId(), 'bob' => $bob->getId(), 'carol' => $carol->getId()];
        $developerCount = $this->entityManager->getRepository(Developer::class)->count([]);

        $tester = $this->runRegeneration();

        $tester->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression('/\b'.$developerCount.'\b/', $tester->getDisplay(), 'The command displays the number of regenerated tokens.');

        $this->entityManager->clear();
        $newTokens = [];
        foreach ($ids as $name => $id) {
            $developer = $this->entityManager->find(Developer::class, $id);
            self::assertNotNull($developer);
            self::assertNotNull($developer->getMcpTokenHash(), $name.' has a token after regeneration.');
            $newTokens[$name] = $this->tokens->reveal($developer);
            self::assertSame(hash('sha256', $newTokens[$name]), $developer->getMcpTokenHash());
        }

        self::assertNotSame($oldTokens['alice'], $newTokens['alice']);
        self::assertNotSame($oldTokens['bob'], $newTokens['bob']);
        self::assertCount(3, array_unique($newTokens));

        // Old tokens no longer authenticate; the new one does (active account).
        self::assertNull($this->tokens->findActiveDeveloperByToken($oldTokens['alice']));
        self::assertSame($ids['alice'], $this->tokens->findActiveDeveloperByToken($newTokens['alice'])?->getId());
        self::assertSame($ids['carol'], $this->tokens->findActiveDeveloperByToken($newTokens['carol'])?->getId());

        // Bob stays deactivated: neither token works now, and only the new one works once reactivated.
        $bob = $this->entityManager->find(Developer::class, $ids['bob']);
        self::assertNotNull($bob);
        self::assertFalse($bob->isActive());
        $bob->activate();
        $this->entityManager->flush();
        self::assertNull($this->tokens->findActiveDeveloperByToken($oldTokens['bob']));
        self::assertSame($ids['bob'], $this->tokens->findActiveDeveloperByToken($newTokens['bob'])?->getId());
    }

    public function testCommandSucceedsWithoutDevelopers(): void
    {
        self::assertSame(0, $this->entityManager->getRepository(Developer::class)->count([]));

        $tester = $this->runRegeneration();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertMatchesRegularExpression('/\b0\b/', $tester->getDisplay());
    }

    private function runRegeneration(): CommandTester
    {
        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('app:mcp-tokens:regenerate'));
        $tester->execute([], ['interactive' => false]);

        return $tester;
    }
}
