<?php

namespace App\Service\Health;

/**
 * Result of an application health check, serialized as-is by the API.
 */
final readonly class HealthStatus
{
    public const string OK = 'ok';
    public const string ERROR = 'error';

    public function __construct(
        public string $status,
        public string $database,
    ) {
    }

    public function isHealthy(): bool
    {
        return self::OK === $this->status;
    }
}
