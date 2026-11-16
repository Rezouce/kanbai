<?php

namespace App\Mcp;

use App\Entity\Developer;
use Mcp\Exception\ToolCallException;
use Psr\Log\LoggerInterface;

/**
 * Turns an unexpected failure of an MCP tool (storage I/O error, database error, bug...) into a
 * readable tool error, instead of the generic JSON-RPC error of the SDK. The detail is logged, but
 * never the arguments of the call nor the token / Authorization header.
 */
final readonly class ToolFailures
{
    public const string INTERNAL_ERROR = 'Internal error, the operation was not applied.';

    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    public function internal(string $tool, \Throwable $exception, ?Developer $developer = null): ToolCallException
    {
        $this->logger->error('MCP tool "{tool}" failed unexpectedly.', [
            'tool' => $tool,
            'developer' => $developer?->getId(),
            'exception' => $exception,
        ]);

        return new ToolCallException(self::INTERNAL_ERROR, 0, $exception);
    }
}
