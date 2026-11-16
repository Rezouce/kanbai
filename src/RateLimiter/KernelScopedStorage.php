<?php

namespace App\RateLimiter;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

/**
 * Rate limiter storage of the test environment only (see rate_limiter.yaml, when@test).
 *
 * The test client reboots the kernel between requests, which would empty a plain
 * InMemoryStorage after each request. The state is therefore held per kernel instance:
 * it survives the reboots of a test, and a new test (new kernel instance) starts empty.
 */
final class KernelScopedStorage implements StorageInterface
{
    /** @var \WeakMap<KernelInterface, InMemoryStorage>|null */
    private static ?\WeakMap $storages = null;

    public function __construct(
        #[Autowire(service: 'kernel')] private readonly KernelInterface $kernel,
    ) {
    }

    public function save(LimiterStateInterface $limiterState): void
    {
        $this->storage()->save($limiterState);
    }

    public function fetch(string $limiterStateId): ?LimiterStateInterface
    {
        return $this->storage()->fetch($limiterStateId);
    }

    public function delete(string $limiterStateId): void
    {
        $this->storage()->delete($limiterStateId);
    }

    private function storage(): InMemoryStorage
    {
        self::$storages ??= new \WeakMap();

        return self::$storages[$this->kernel] ??= new InMemoryStorage();
    }
}
