<?php

namespace App\Tests\Unit\Infrastructure;

use App\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract of App\Kernel::getCacheDir() regarding the TEST_TOKEN env var
 * (per-agent isolation of the test environment, see bin/test.ps1):
 * - env "test" + non-empty token: <project>/var/cache/test<token>;
 * - env "test" without token (unset or empty): <project>/var/cache/test, as before;
 * - any other env: the token is ignored;
 * - env "test" + token not matching ^[A-Za-z0-9_]{1,20}$: \InvalidArgumentException
 *   (the token ends up in paths and database names: no traversal, no spaces).
 */
final class KernelCacheDirTest extends TestCase
{
    private string|false $previousEnv = false;
    private mixed $previousServer = null;
    private mixed $previousEnvArray = null;
    private bool $hadServer = false;
    private bool $hadEnvArray = false;

    protected function setUp(): void
    {
        $this->previousEnv = getenv('TEST_TOKEN');
        $this->hadServer = \array_key_exists('TEST_TOKEN', $_SERVER);
        $this->previousServer = $_SERVER['TEST_TOKEN'] ?? null;
        $this->hadEnvArray = \array_key_exists('TEST_TOKEN', $_ENV);
        $this->previousEnvArray = $_ENV['TEST_TOKEN'] ?? null;
    }

    protected function tearDown(): void
    {
        if (false === $this->previousEnv) {
            putenv('TEST_TOKEN');
        } else {
            putenv('TEST_TOKEN='.$this->previousEnv);
        }

        if ($this->hadServer) {
            $_SERVER['TEST_TOKEN'] = $this->previousServer;
        } else {
            unset($_SERVER['TEST_TOKEN']);
        }

        if ($this->hadEnvArray) {
            $_ENV['TEST_TOKEN'] = $this->previousEnvArray;
        } else {
            unset($_ENV['TEST_TOKEN']);
        }
    }

    public function testTestEnvironmentWithoutTokenUsesTheHistoricalCacheDir(): void
    {
        self::setToken(null);

        self::assertSame(self::projectDir().'/var/cache/test', self::cacheDir('test'));
    }

    public function testTestEnvironmentWithEmptyTokenUsesTheHistoricalCacheDir(): void
    {
        self::setToken('');

        self::assertSame(self::projectDir().'/var/cache/test', self::cacheDir('test'));
    }

    public function testTestEnvironmentWithTokenSuffixesTheCacheDir(): void
    {
        self::setToken('_a1');

        self::assertSame(self::projectDir().'/var/cache/test_a1', self::cacheDir('test'));
    }

    public function testOtherEnvironmentsIgnoreTheToken(): void
    {
        self::setToken('_a1');

        self::assertSame(self::projectDir().'/var/cache/dev', self::cacheDir('dev'));
    }

    #[DataProvider('invalidTokens')]
    public function testInvalidTokenIsRejectedInTestEnvironment(string $token): void
    {
        self::setToken($token);

        $this->expectException(\InvalidArgumentException::class);

        new Kernel('test', true)->getCacheDir();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTokens(): iterable
    {
        yield 'path traversal' => ['../x'];
        yield 'space' => ['a b'];
        yield 'dash' => ['a-b'];
        yield 'too long' => [str_repeat('a', 21)];
    }

    private static function setToken(?string $token): void
    {
        if (null === $token) {
            putenv('TEST_TOKEN');
            unset($_SERVER['TEST_TOKEN'], $_ENV['TEST_TOKEN']);

            return;
        }

        putenv('TEST_TOKEN='.$token);
        $_SERVER['TEST_TOKEN'] = $token;
        $_ENV['TEST_TOKEN'] = $token;
    }

    private static function cacheDir(string $environment): string
    {
        return self::normalize(new Kernel($environment, true)->getCacheDir());
    }

    private static function projectDir(): string
    {
        return self::normalize(\dirname(__DIR__, 3));
    }

    private static function normalize(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }
}
