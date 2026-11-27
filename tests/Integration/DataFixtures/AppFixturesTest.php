<?php

namespace App\Tests\Integration\DataFixtures;

use App\DataFixtures\AppFixtures;
use App\Repository\DeveloperRepository;
use App\Tests\Integration\Attachment\TestStorageDirectoryTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The demo seed, loaded the way a developer does it: doctrine:fixtures:load, through the console
 * application (so its console events, the stored files cleanup included, run).
 */
final class AppFixturesTest extends KernelTestCase
{
    use TestStorageDirectoryTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        self::wipeStorageDirectory();
    }

    protected function tearDown(): void
    {
        self::wipeStorageDirectory();
        parent::tearDown();
    }

    public function testTheSeedLoadsAndCanBeReplayed(): void
    {
        $this->loadFixtures();
        $this->loadFixtures();

        $connection = self::getContainer()->get(Connection::class);
        self::assertSame(6, (int) $connection->fetchOne('SELECT COUNT(*) FROM developer'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM developer WHERE active = false'));
        self::assertSame(22, (int) $connection->fetchOne('SELECT COUNT(*) FROM task'));

        $sprints = $connection->fetchAllAssociative(
            'SELECT t.name AS team, s.number, s.ended_at IS NULL AS active, s.started_at < NOW() - INTERVAL \'7 days\' AS past FROM sprint s JOIN team t ON t.id = s.team_id ORDER BY s.number',
        );
        self::assertSame([
            ['team' => 'Régalien', 'number' => 1, 'active' => false, 'past' => true],
            ['team' => 'Régalien', 'number' => 2, 'active' => true, 'past' => true],
        ], $sprints);

        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM task WHERE blocked = true'));
        self::assertSame(['Ancienne équipe Extranet'], $connection->fetchFirstColumn('SELECT name FROM team WHERE archived = true'));
        self::assertSame(['Ancien extranet'], $connection->fetchFirstColumn('SELECT name FROM project WHERE archived = true'));
    }

    public function testTheDemoAccountsUseTheDemoPassword(): void
    {
        $this->loadFixtures();

        $alice = self::getContainer()->get(DeveloperRepository::class)->findOneByEmail('alice@kanbai.test');
        self::assertNotNull($alice);
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($alice, AppFixtures::DEMO_PASSWORD));
        self::assertSame('Régalien', $alice->getSelectedTeam()?->getName());
    }

    public function testLoadingDeletesTheStoredFilesOfThePreviousData(): void
    {
        $attachment = $this->writeStoredFile('');
        $avatar = $this->writeStoredFile('avatars');
        $other = self::storageDirectory().\DIRECTORY_SEPARATOR.'notes.txt';
        new Filesystem()->dumpFile($other, 'not a stored file');

        $tester = $this->loadFixtures();

        self::assertFileDoesNotExist($attachment);
        self::assertFileDoesNotExist($avatar);
        self::assertFileExists($other, 'Only files named like a storage key are deleted.');
        self::assertStringContainsString('deleted 2 stored file(s)', $tester->getDisplay());
    }

    public function testAFailedLoadDeletesNoStoredFile(): void
    {
        $attachment = $this->writeStoredFile('');

        $tester = $this->runFixturesLoad(['--group' => ['no-such-group']]);

        self::assertNotSame(0, $tester->getStatusCode());
        self::assertFileExists($attachment);
    }

    public function testADryRunDeletesNoStoredFile(): void
    {
        $attachment = $this->writeStoredFile('');

        $tester = $this->runFixturesLoad(['--dry-run' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertFileExists($attachment);
    }

    public function testADeclinedConfirmationDeletesNoStoredFile(): void
    {
        $attachment = $this->writeStoredFile('');

        $application = new Application(self::$kernel ?? self::bootKernel());
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->setInputs(['no']);
        $tester->run(['command' => 'doctrine:fixtures:load'], ['interactive' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertFileExists($attachment);
    }

    private function loadFixtures(): ApplicationTester
    {
        $tester = $this->runFixturesLoad();
        $tester->assertCommandIsSuccessful();

        return $tester;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runFixturesLoad(array $options = []): ApplicationTester
    {
        $application = new Application(self::$kernel ?? self::bootKernel());
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'doctrine:fixtures:load'] + $options, ['interactive' => false]);

        return $tester;
    }

    /**
     * A file at "<storage dir>/<subdirectory>/<2 first key chars>/<key>", referenced by no row.
     */
    private function writeStoredFile(string $subdirectory): string
    {
        $key = bin2hex(random_bytes(16));
        $path = implode(\DIRECTORY_SEPARATOR, array_filter([self::storageDirectory(), $subdirectory, substr($key, 0, 2), $key], static fn (string $part): bool => '' !== $part));
        new Filesystem()->dumpFile($path, 'left behind');

        return $path;
    }
}
