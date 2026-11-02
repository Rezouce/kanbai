<?php

namespace App\Tests\Integration\Attachment;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Access to the attachment storage directory of the test environment
 * (container parameter "kanbai.storage_dir", from env KANBAI_STORAGE_DIR),
 * wiped after each test: files are not covered by the database rollback.
 */
trait TestStorageDirectoryTrait
{
    private static function storageDirectory(): string
    {
        $directory = static::getContainer()->getParameter('kanbai.storage_dir');
        self::assertIsString($directory);
        self::assertNotSame('', $directory);
        // Safety net: never wipe a real storage directory.
        self::assertStringContainsString('test', basename($directory), 'The test storage directory name must contain "test".');

        return $directory;
    }

    private static function wipeStorageDirectory(): void
    {
        if (!static::$booted) {
            return;
        }

        $directory = self::storageDirectory();
        new Filesystem()->remove($directory);
    }

    private static function assertPathIsInsideStorage(string $path): void
    {
        $directory = realpath(self::storageDirectory());
        $real = realpath($path);

        self::assertNotFalse($directory);
        self::assertNotFalse($real, sprintf('%s does not exist.', $path));
        self::assertStringStartsWith(rtrim($directory, '/\\').\DIRECTORY_SEPARATOR, $real);
    }
}
