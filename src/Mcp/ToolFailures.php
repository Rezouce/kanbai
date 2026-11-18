<?php

namespace App\Mcp;

use App\Entity\Developer;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception as DbalException;
use Mcp\Exception\ToolCallException;
use Psr\Log\LoggerInterface;

/**
 * Turns an unexpected failure of an MCP tool (storage I/O error, database error, bug...) into a
 * readable tool error, instead of the generic JSON-RPC error of the SDK.
 *
 * The detail is logged, but never the arguments of the call nor the token / Authorization header
 * (TASK 200): the exception itself is not handed to the logger, since a formatter would render its
 * message and a trace with arguments. For the exception and each chained one, the log carries its
 * class, its code and its trace as "file:line class->function()" frames, without arguments. The
 * messages of the database exceptions (DBAL, PDO) are not logged, because PostgreSQL repeats the
 * offending values in them ("DETAIL: Key (title)=(...)"); only their SQLSTATE is, when known.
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
        $failures = self::describe($exception);
        // The classes of the chain are in the message itself, so that the line is readable on its own.
        $this->logger->error(\sprintf(
            'MCP tool "%s" failed unexpectedly: %s.',
            $tool,
            implode(' <- ', array_map(static fn (array $failure): string => $failure['class'], $failures)),
        ), [
            'tool' => $tool,
            'developer' => $developer?->getId(),
            'failures' => $failures,
        ]);

        return new ToolCallException(self::INTERNAL_ERROR, 0, $exception);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function describe(\Throwable $exception): array
    {
        $failures = [];
        for ($current = $exception; null !== $current; $current = $current->getPrevious()) {
            $failure = ['class' => $current::class, 'code' => $current->getCode()];
            if (self::isDatabaseFailure($current)) {
                $sqlState = method_exists($current, 'getSQLState') ? $current->getSQLState() : null;
                if (\is_string($sqlState)) {
                    $failure['sqlState'] = $sqlState;
                }
            } else {
                $failure['message'] = $current->getMessage();
            }
            $failure['trace'] = self::frames($current);
            $failures[] = $failure;
        }

        return $failures;
    }

    private static function isDatabaseFailure(\Throwable $exception): bool
    {
        return $exception instanceof DbalException || $exception instanceof \PDOException || $exception instanceof DriverException;
    }

    /**
     * @return list<string>
     */
    private static function frames(\Throwable $exception): array
    {
        $frames = [\sprintf('%s:%d', $exception->getFile(), $exception->getLine())];
        foreach ($exception->getTrace() as $frame) {
            $frames[] = \sprintf(
                '%s:%s %s%s%s()',
                $frame['file'] ?? '[internal]',
                $frame['line'] ?? '?',
                $frame['class'] ?? '',
                $frame['type'] ?? '',
                $frame['function'],
            );
        }

        return $frames;
    }
}
