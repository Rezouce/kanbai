<?php

namespace App\Tests\Unit\Infrastructure;

use PHPUnit\Framework\TestCase;

/**
 * Static checks on bin/test.ps1, the entry point that runs the test suite in an
 * environment isolated by TEST_TOKEN (database, storage and cache dirs per token).
 */
final class TestScriptTest extends TestCase
{
    private static function script(): string
    {
        $path = \dirname(__DIR__, 3).'/bin/test.ps1';
        self::assertFileExists($path);

        $content = file_get_contents($path);
        self::assertIsString($content);

        return $content;
    }

    public function testScriptDeclaresTokenAndDropParameters(): void
    {
        $script = self::script();

        self::assertMatchesRegularExpression('/param\s*\(/i', $script);
        self::assertMatchesRegularExpression('/\[string\]\s*\$Token\b/i', $script);
        self::assertMatchesRegularExpression('/\[switch\]\s*\$Drop\b/i', $script);
    }

    public function testScriptValidatesTheToken(): void
    {
        $script = self::script();

        // ^[A-Za-z0-9_]{1,20}$ or an equivalent spelling (\w is not equivalent: it is Unicode-aware in .NET).
        self::assertMatchesRegularExpression('/\^\[(A-Za-z0-9_|a-zA-Z0-9_|A-Za-z_0-9|a-zA-Z_0-9|_A-Za-z0-9|_a-zA-Z0-9)\]\{1,20\}\$/', $script);
    }

    public function testScriptSetsTheTestTokenEnvironmentVariable(): void
    {
        self::assertMatchesRegularExpression('/\$env:TEST_TOKEN\s*=/i', self::script());
    }

    public function testScriptPreparesTheTestDatabase(): void
    {
        $script = self::script();

        self::assertMatchesRegularExpression('/doctrine:database:create[^\r\n]*--if-not-exists[^\r\n]*--env[= ]test|doctrine:database:create[^\r\n]*--env[= ]test[^\r\n]*--if-not-exists/', $script);
        self::assertMatchesRegularExpression('/doctrine:migrations:migrate[^\r\n]*--no-interaction/', $script);
        self::assertMatchesRegularExpression('/doctrine:migrations:migrate[^\r\n]*--env[= ]test/', $script);
    }

    public function testScriptForwardsRemainingArgumentsToPhpunit(): void
    {
        $script = self::script();

        self::assertMatchesRegularExpression('/ValueFromRemainingArguments/i', $script);
        self::assertMatchesRegularExpression('/bin[\/\\\\]phpunit[^\r\n]*@?\$\w+/i', $script);
    }

    public function testDropModeDropsTheDatabaseAndRemovesTheDirectories(): void
    {
        $script = self::script();

        self::assertMatchesRegularExpression('/doctrine:database:drop[^\r\n]*--force/', $script);
        self::assertMatchesRegularExpression('/storage_test/', $script);
        self::assertMatchesRegularExpression('/cache[\/\\\\]test/', $script);
        self::assertMatchesRegularExpression('/Remove-Item/i', $script);
    }
}
