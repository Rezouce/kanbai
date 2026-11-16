<?php

namespace App;

use App\DependencyInjection\Compiler\ExcludeMcpFromProfilerPass;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function boot(): void
    {
        // Convention: every date is handled and stored in UTC (see docs/architecture.md).
        // Conversion to the user's timezone happens only at display time, in the frontend.
        date_default_timezone_set('UTC');

        parent::boot();
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new ExcludeMcpFromProfilerPass());
    }

    /**
     * Per-agent isolation of the test environment (see README "Running tests in parallel"):
     * in env "test", the optional TEST_TOKEN env var (ParaTest convention, e.g. "_a1")
     * suffixes the cache dir, like it suffixes the test database (doctrine.yaml) and the
     * test storage dir (services.yaml). Without a token: the historical var/cache/test.
     */
    public function getCacheDir(): string
    {
        $cacheDir = parent::getCacheDir();

        if ('test' !== $this->environment) {
            return $cacheDir;
        }

        $token = self::testToken();

        return '' === $token ? $cacheDir : $cacheDir.$token;
    }

    /**
     * TEST_TOKEN comes from the process environment (Dotenv never overrides it), read with
     * the same precedence as Symfony's %env()% ($_SERVER, then $_ENV, then getenv()).
     *
     * @throws \InvalidArgumentException when the token is not ^[A-Za-z0-9_]{1,20}$ (it ends
     *                                   up in paths and database names)
     */
    private static function testToken(): string
    {
        $token = $_SERVER['TEST_TOKEN'] ?? $_ENV['TEST_TOKEN'] ?? getenv('TEST_TOKEN');

        if (false === $token || null === $token || '' === $token) {
            return '';
        }

        if (!\is_string($token) || 1 !== preg_match('/^[A-Za-z0-9_]{1,20}$/', $token)) {
            throw new \InvalidArgumentException(\sprintf('Invalid TEST_TOKEN "%s": expected ^[A-Za-z0-9_]{1,20}$.', \is_scalar($token) ? (string) $token : get_debug_type($token)));
        }

        return $token;
    }

    /**
     * @return list<string> An array of allowed values for APP_ENV
     */
    private function getAllowedEnvs(): array
    {
        return ['prod', 'dev', 'test'];
    }
}
