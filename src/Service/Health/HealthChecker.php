<?php

namespace App\Service\Health;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * Checks that the application and its database are operational.
 */
final readonly class HealthChecker
{
    public function __construct(
        private Connection $connection,
        private LoggerInterface $logger,
    ) {
    }

    public function check(): HealthStatus
    {
        $database = $this->isDatabaseReachable() ? HealthStatus::OK : HealthStatus::ERROR;

        return new HealthStatus(
            status: HealthStatus::OK === $database ? HealthStatus::OK : HealthStatus::ERROR,
            database: $database,
        );
    }

    private function isDatabaseReachable(): bool
    {
        try {
            return 1 === (int) $this->connection->fetchOne('SELECT 1');
        } catch (\Throwable $e) {
            $this->logger->error('Health check: database is unreachable.', ['exception' => $e]);

            return false;
        }
    }
}
