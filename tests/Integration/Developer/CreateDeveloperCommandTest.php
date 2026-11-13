<?php

namespace App\Tests\Integration\Developer;

use App\Entity\Developer;
use App\Repository\DeveloperRepository;
use App\Service\Developer\DeveloperRegistration;
use App\Service\Developer\McpTokenManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * TASK 144: `app:developer:create <email> <name>` creates the first account of a fresh install
 * (every other account is created through an invitation, which requires a session).
 *
 * Contract:
 * - the password is asked as a hidden question in interactive mode, read on standard input with
 *   --password-stdin in non-interactive mode; it is never accepted as an argument or an option,
 *   and never displayed;
 * - the created account is active, has an MCP token and can log in through POST /api/login;
 * - duplicate email, invalid email or name, password shorter than 12 characters, or no password
 *   source: non-zero exit code, readable message, and no account created.
 *
 * WebTestCase (a KernelTestCase) is used only to check the login over HTTP.
 */
final class CreateDeveloperCommandTest extends WebTestCase
{
    private const string PASSWORD = 'S3cret-password!';

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testInteractiveCreationAsksTheHiddenPasswordAndTheAccountCanLogIn(): void
    {
        $tester = $this->command();
        $tester->setInputs([self::PASSWORD]);
        $tester->execute(['email' => 'alice@example.test', 'name' => 'Alice'], ['interactive' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertStringNotContainsString(self::PASSWORD, $tester->getDisplay(), 'The password is never displayed.');
        self::assertStringContainsString('alice@example.test', $tester->getDisplay());

        $developer = $this->findDeveloper('alice@example.test');
        self::assertNotNull($developer);
        self::assertSame('Alice', $developer->getName());
        self::assertTrue($developer->isActive());
        self::assertNotNull($developer->getMcpTokenHash(), 'The account has an MCP token.');
        $token = self::getContainer()->get(McpTokenManager::class)->reveal($developer);
        self::assertSame($developer->getId(), self::getContainer()->get(McpTokenManager::class)->findActiveDeveloperByToken($token)?->getId());

        $this->client->jsonRequest('POST', '/api/login', ['email' => 'alice@example.test', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
        $this->client->request('GET', '/api/me');
        self::assertResponseIsSuccessful();
        self::assertSame('alice@example.test', json_decode((string) $this->client->getResponse()->getContent(), true)['email']);
    }

    public function testNonInteractiveCreationReadsThePasswordOnStandardInput(): void
    {
        $tester = $this->command();
        $tester->setInputs([self::PASSWORD]);
        $tester->execute(['email' => 'bob@example.test', 'name' => 'Bob', '--password-stdin' => true], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        self::assertStringNotContainsString(self::PASSWORD, $tester->getDisplay());
        self::assertNotNull($this->findDeveloper('bob@example.test'));

        $this->client->jsonRequest('POST', '/api/login', ['email' => 'bob@example.test', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(200);
    }

    public function testNonInteractiveCreationWithoutPasswordStdinIsRefused(): void
    {
        $tester = $this->command();
        $status = $tester->execute(['email' => 'bob@example.test', 'name' => 'Bob'], ['interactive' => false]);

        self::assertNotSame(Command::SUCCESS, $status);
        self::assertStringContainsString('--password-stdin', $tester->getDisplay());
        self::assertSame(0, $this->developerCount());
    }

    public function testDuplicateEmailIsRefused(): void
    {
        self::getContainer()->get(DeveloperRegistration::class)->register('alice@example.test', 'Alice', self::PASSWORD);

        $tester = $this->command();
        $tester->setInputs(['Another-password!']);
        $status = $tester->execute(['email' => 'ALICE@example.test', 'name' => 'Other Alice', '--password-stdin' => true], ['interactive' => false]);

        self::assertNotSame(Command::SUCCESS, $status);
        self::assertStringContainsString('already exists', $tester->getDisplay());
        self::assertSame(1, $this->developerCount());
        self::assertSame('Alice', $this->findDeveloper('alice@example.test')?->getName());
    }

    public function testPasswordShorterThanTwelveCharactersIsRefused(): void
    {
        $tester = $this->command();
        $tester->setInputs(['short-pass1']); // 11 characters
        $status = $tester->execute(['email' => 'alice@example.test', 'name' => 'Alice', '--password-stdin' => true], ['interactive' => false]);

        self::assertNotSame(Command::SUCCESS, $status);
        self::assertStringContainsString('12', $tester->getDisplay(), 'The message gives the minimum length.');
        self::assertStringNotContainsString('short-pass1', $tester->getDisplay());
        self::assertSame(0, $this->developerCount());
    }

    public function testExactlyTwelveCharactersIsAccepted(): void
    {
        $tester = $this->command();
        $tester->setInputs(['twelve-chars']);
        $tester->execute(['email' => 'alice@example.test', 'name' => 'Alice', '--password-stdin' => true], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        self::assertSame(1, $this->developerCount());
    }

    public function testInvalidEmailIsRefused(): void
    {
        $tester = $this->command();
        $tester->setInputs([self::PASSWORD]);
        $status = $tester->execute(['email' => 'not-an-email', 'name' => 'Alice', '--password-stdin' => true], ['interactive' => false]);

        self::assertNotSame(Command::SUCCESS, $status);
        self::assertStringContainsString('email', strtolower($tester->getDisplay()));
        self::assertSame(0, $this->developerCount());
    }

    public function testBlankNameIsRefused(): void
    {
        $tester = $this->command();
        $tester->setInputs([self::PASSWORD]);
        $status = $tester->execute(['email' => 'alice@example.test', 'name' => '   ', '--password-stdin' => true], ['interactive' => false]);

        self::assertNotSame(Command::SUCCESS, $status);
        self::assertStringContainsString('name', strtolower($tester->getDisplay()));
        self::assertSame(0, $this->developerCount());
    }

    public function testThePasswordIsNeverAcceptedAsAnArgumentOrOption(): void
    {
        $definition = $this->command(); // ensures the command exists
        $command = (new Application(self::$kernel))->find('app:developer:create');

        self::assertSame(['email', 'name'], array_keys($command->getDefinition()->getArguments()));
        self::assertFalse($command->getDefinition()->hasOption('password'));

        try {
            $definition->execute(['email' => 'alice@example.test', 'name' => 'Alice', '--password' => self::PASSWORD], ['interactive' => false]);
            self::fail('A --password option must be rejected.');
        } catch (ConsoleException) {
        }

        try {
            $definition->execute(['email' => 'alice@example.test', 'name' => 'Alice', 'password' => self::PASSWORD], ['interactive' => false]);
            self::fail('A third (password) argument must be rejected.');
        } catch (ConsoleException) {
        }

        self::assertSame(0, $this->developerCount());
    }

    private function command(): CommandTester
    {
        $application = new Application(self::$kernel);

        return new CommandTester($application->find('app:developer:create'));
    }

    private function findDeveloper(string $email): ?Developer
    {
        $this->entityManager->clear();

        return self::getContainer()->get(DeveloperRepository::class)->findOneByEmail($email);
    }

    private function developerCount(): int
    {
        $this->entityManager->clear();

        return $this->entityManager->getRepository(Developer::class)->count([]);
    }
}
