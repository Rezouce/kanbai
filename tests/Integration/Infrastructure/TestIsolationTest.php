<?php

namespace App\Tests\Integration\Infrastructure;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Several agents may run the test suite at the same time on one machine. Each run is
 * isolated by the optional env var TEST_TOKEN (ParaTest convention, e.g. "_a1"), which
 * suffixes the test database, the test storage directory and the test cache directory.
 * Without a token, the historical names are used (app_test, var/storage_test, var/cache/test).
 *
 * These assertions hold for the current process, whatever its token (see bin/test.ps1).
 */
final class TestIsolationTest extends KernelTestCase
{
    public function testDatabaseNameIsSuffixedWithTheToken(): void
    {
        self::bootKernel();

        /** @var Connection $connection */
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');

        self::assertSame('app_test'.self::token(), (string) $connection->fetchOne('SELECT current_database()'));
    }

    public function testStorageDirectoryIsSuffixedWithTheToken(): void
    {
        self::bootKernel();

        $directory = self::getContainer()->getParameter('kanbai.storage_dir');
        self::assertIsString($directory);

        self::assertStringEndsWith('/var/storage_test'.self::token(), self::normalize($directory));
        self::assertStringContainsString('test', basename($directory));
    }

    public function testCacheDirectoryIsSuffixedWithTheToken(): void
    {
        $kernel = self::bootKernel();

        $cacheDir = self::getContainer()->getParameter('kernel.cache_dir');
        self::assertIsString($cacheDir);

        self::assertStringEndsWith('/var/cache/test'.self::token(), self::normalize($cacheDir));
        self::assertSame(self::normalize($kernel->getCacheDir()), self::normalize($cacheDir));
    }

    private static function token(): string
    {
        $token = getenv('TEST_TOKEN');
        if (false === $token || '' === $token) {
            $token = $_SERVER['TEST_TOKEN'] ?? $_ENV['TEST_TOKEN'] ?? '';
        }

        return \is_string($token) ? $token : '';
    }

    private static function normalize(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }
}
