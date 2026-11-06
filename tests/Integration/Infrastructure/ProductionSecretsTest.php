<?php

namespace App\Tests\Integration\Infrastructure;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * TASK 078: the application refuses to start in env "prod" when APP_SECRET or
 * MCP_TOKEN_ENCRYPTION_KEY is a versioned value (the exposed former defaults) or the
 * placeholder/empty value of the tracked .env file.
 *
 * The check lives in the code (kernel boot, listener, or container compilation): this test
 * boots a real "prod" kernel (fresh cache dir per case, so a compile-time check is exercised
 * too) and handles GET /api/health without catching exceptions. A refused configuration must
 * throw an exception whose message (or a previous one) names the faulty variable. A valid
 * configuration must answer normally (200, or 503 when the database is unreachable).
 *
 * The dev and test environments are not concerned (the rest of the suite runs in "test").
 */
final class ProductionSecretsTest extends TestCase
{
    private const array VARIABLES = ['APP_SECRET', 'MCP_TOKEN_ENCRYPTION_KEY'];

    /** @var array<string, array{server: mixed, env: mixed, getenv: string|false, hadServer: bool, hadEnv: bool}> */
    private array $saved = [];

    private ?string $cacheDir = null;

    protected function setUp(): void
    {
        foreach (self::VARIABLES as $name) {
            $this->saved[$name] = [
                'server' => $_SERVER[$name] ?? null,
                'env' => $_ENV[$name] ?? null,
                'getenv' => getenv($name),
                'hadServer' => \array_key_exists($name, $_SERVER),
                'hadEnv' => \array_key_exists($name, $_ENV),
            ];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $saved) {
            if ($saved['hadServer']) {
                $_SERVER[$name] = $saved['server'];
            } else {
                unset($_SERVER[$name]);
            }
            if ($saved['hadEnv']) {
                $_ENV[$name] = $saved['env'];
            } else {
                unset($_ENV[$name]);
            }
            false === $saved['getenv'] ? putenv($name) : putenv($name.'='.$saved['getenv']);
        }

        if (null !== $this->cacheDir) {
            new Filesystem()->remove($this->cacheDir);
        }
    }

    public function testProductionStartsWithFreshSecrets(): void
    {
        self::setVariable('APP_SECRET', bin2hex(random_bytes(16)));
        self::setVariable('MCP_TOKEN_ENCRYPTION_KEY', bin2hex(random_bytes(32)));

        $response = $this->handleInProd();

        self::assertContains($response->getStatusCode(), [200, 503]);
    }

    #[DataProvider('refusedConfigurations')]
    public function testProductionRefusesAVersionedOrPlaceholderSecret(string $faulty, string $appSecret, string $mcpKey): void
    {
        self::setVariable('APP_SECRET', $appSecret);
        self::setVariable('MCP_TOKEN_ENCRYPTION_KEY', $mcpKey);

        try {
            $this->handleInProd();
        } catch (\Throwable $e) {
            $messages = [];
            for ($current = $e; null !== $current; $current = $current->getPrevious()) {
                $messages[] = $current->getMessage();
            }

            self::assertStringContainsString($faulty, implode("\n", $messages), 'The refusal must name the faulty variable.');

            return;
        }

        self::fail(\sprintf('The "prod" environment started with a versioned or placeholder %s.', $faulty));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function refusedConfigurations(): iterable
    {
        $freshSecret = bin2hex(random_bytes(16));
        $freshKey = bin2hex(random_bytes(32));
        $tracked = self::trackedDefaults();

        yield 'exposed former dev MCP key' => ['MCP_TOKEN_ENCRYPTION_KEY', $freshSecret, 'a80b69c575551003b266aa85'.'d88f1fb00fd1a372d6c10717492a775b379c1745'];
        yield 'exposed former test MCP key' => ['MCP_TOKEN_ENCRYPTION_KEY', $freshSecret, '5d554ddc30c08278154e219c'.'18faf0893c0d51b7cc33634761c9461438807d46'];
        yield 'MCP key of the tracked .env (placeholder)' => ['MCP_TOKEN_ENCRYPTION_KEY', $freshSecret, $tracked['MCP_TOKEN_ENCRYPTION_KEY'] ?? ''];
        yield 'exposed former dev APP_SECRET' => ['APP_SECRET', '1b3760817582f57f'.'b82ec477cde1f810', $freshKey];
        yield 'APP_SECRET of the tracked .env (placeholder)' => ['APP_SECRET', $tracked['APP_SECRET'] ?? '', $freshKey];
    }

    private function handleInProd(): \Symfony\Component\HttpFoundation\Response
    {
        $this->cacheDir = \dirname(__DIR__, 3).'/var/cache/prod_secrets_'.bin2hex(random_bytes(4));

        $kernel = new ProductionSecretsTestKernel('prod', false, $this->cacheDir);
        try {
            return $kernel->handle(Request::create('/api/health'), HttpKernelInterface::MAIN_REQUEST, false);
        } finally {
            $kernel->shutdown();
        }
    }

    private static function setVariable(string $name, string $value): void
    {
        $_SERVER[$name] = $value;
        $_ENV[$name] = $value;
        putenv($name.'='.$value);
    }

    /**
     * @return array<string, string> values defined by the tracked .env file
     */
    private static function trackedDefaults(): array
    {
        $path = \dirname(__DIR__, 3).'/.env';
        $content = file_get_contents($path);
        self::assertIsString($content);

        return new Dotenv()->parse($content, $path);
    }
}
