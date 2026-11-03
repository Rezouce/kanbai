<?php

namespace App\Tests\Integration\Infrastructure;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class BootstrapTest extends KernelTestCase
{
    public function testKernelBootsInTestEnvironment(): void
    {
        $kernel = self::bootKernel();

        self::assertSame('test', $kernel->getEnvironment());
        self::assertTrue(self::getContainer()->has('doctrine.dbal.default_connection'));
    }

    public function testDatabaseConnectionExecutesQuery(): void
    {
        self::bootKernel();

        /** @var Connection $connection */
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');

        self::assertSame(1, (int) $connection->fetchOne('SELECT 1'));
    }

    public function testDatabaseIsPostgreSqlTestDatabase(): void
    {
        self::bootKernel();

        /** @var Connection $connection */
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');

        self::assertStringContainsString('PostgreSQL', (string) $connection->fetchOne('SELECT version()'));
        self::assertSame('app_test'.self::token(), (string) $connection->fetchOne('SELECT current_database()'));
    }

    private static function token(): string
    {
        $token = getenv('TEST_TOKEN');
        if (false === $token || '' === $token) {
            $token = $_SERVER['TEST_TOKEN'] ?? $_ENV['TEST_TOKEN'] ?? '';
        }

        return \is_string($token) ? $token : '';
    }

    public function testMigrationsAreOperationalAndUpToDate(): void
    {
        $kernel = self::bootKernel();
        $application = new Application($kernel);

        $tester = new CommandTester($application->find('doctrine:migrations:up-to-date'));
        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
    }
}
