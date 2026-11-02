<?php

namespace App\Tests\Unit\Infrastructure;

use PHPUnit\Framework\TestCase;

final class SensitiveConfigurationTest extends TestCase
{
    public function testLocalEnvironmentFilesAreIgnoredByGit(): void
    {
        $gitignore = file_get_contents(\dirname(__DIR__, 3).'/.gitignore');
        self::assertIsString($gitignore);

        $lines = array_map('trim', explode("\n", $gitignore));

        self::assertContains('/.env.local', $lines);
        self::assertContains('/.env.*.local', $lines);
    }
}
