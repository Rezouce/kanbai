<?php

namespace App\Tests\Integration\Infrastructure;

use App\Kernel;

/**
 * The application kernel with an isolated cache dir (see ProductionSecretsTest).
 */
final class ProductionSecretsTestKernel extends Kernel
{
    public function __construct(string $environment, bool $debug, private readonly string $isolatedCacheDir)
    {
        parent::__construct($environment, $debug);
    }

    public function getCacheDir(): string
    {
        return $this->isolatedCacheDir;
    }
}
