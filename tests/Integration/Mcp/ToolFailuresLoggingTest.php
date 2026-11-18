<?php

namespace App\Tests\Integration\Mcp;

use App\Mcp\ToolFailures;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TASK 200 (point 3, decision TASK 172 (3): "the detail is logged without the arguments nor the
 * token"): when an MCP tool fails on a database error, ToolFailures logs the class of the
 * exception and where it was thrown (trace), but never a value of the arguments of the call.
 *
 * PostgreSQL repeats the offending values in its messages (unique violation:
 * "DETAIL: Key (title)=(...) already exists."), and a PHP trace may carry the arguments of the
 * calls. The failure below is a real DBAL exception raised by PostgreSQL from a recognizable title,
 * passed through a function that receives the title as argument.
 */
final class ToolFailuresLoggingTest extends KernelTestCase
{
    private const string MARKER = 'Zq9Secret';

    /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
    private array $records = [];

    public function testADatabaseFailureIsLoggedWithoutTheValuesOfTheArguments(): void
    {
        $exception = $this->uniqueViolationOn(self::MARKER.' title '.bin2hex(random_bytes(4)));
        self::assertStringContainsString(self::MARKER, $exception->getMessage(), 'The database error must repeat the value for the test to be meaningful.');

        $failure = $this->failures()->internal('create_task', $exception);

        self::assertSame(ToolFailures::INTERNAL_ERROR, $failure->getMessage());
        $logged = $this->loggedText();
        self::assertFalse(str_contains($logged, self::MARKER), 'The log must not contain a value of the arguments of the call.');
        self::assertStringContainsString('create_task', $logged);
        self::assertStringContainsString($exception::class, $logged, 'The class of the exception is logged.');
        self::assertStringContainsString(basename(__FILE__), $logged, 'The trace (files and lines) is logged.');
    }

    public function testAChainedDatabaseFailureIsLoggedWithoutTheValuesOfTheArguments(): void
    {
        $previous = $this->uniqueViolationOn(self::MARKER.' comment '.bin2hex(random_bytes(4)));
        $exception = new \RuntimeException('The comment could not be stored.', 0, $previous);

        $this->failures()->internal('add_comment', $exception);

        $logged = $this->loggedText();
        self::assertFalse(str_contains($logged, self::MARKER), 'The log must not contain a value of the arguments of the call.');
        self::assertStringContainsString($previous::class, $logged, 'The chained exceptions are identified.');
    }

    // ---------------------------------------------------------------- helpers

    /** Inserts $title twice in a unique column, inside a savepoint (the test transaction stays usable). */
    private function uniqueViolationOn(string $title): DbalException
    {
        self::bootKernel();
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('CREATE TEMPORARY TABLE IF NOT EXISTS task200_titles (title VARCHAR(255) NOT NULL UNIQUE)');
        $connection->createSavepoint('task200');

        try {
            $connection->executeStatement('INSERT INTO task200_titles (title) VALUES (?)', [$title]);
            $connection->executeStatement('INSERT INTO task200_titles (title) VALUES (?)', [$title]);
        } catch (DbalException $exception) {
            return $exception;
        } finally {
            $connection->rollbackSavepoint('task200');
        }

        self::fail('A unique violation was expected.');
    }

    private function failures(): ToolFailures
    {
        $records = &$this->records;
        $logger = new class($records) extends AbstractLogger {
            /** @param list<array{level: mixed, message: string, context: array<mixed>}> $records */
            public function __construct(private array &$records)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        return new ToolFailures($logger);
    }

    /** Everything a log handler could write: messages, context values, and any Throwable as a formatter renders it (messages, traces with arguments, chain). */
    private function loggedText(): string
    {
        self::assertNotEmpty($this->records, 'The failure must be logged.');
        $text = '';
        foreach ($this->records as $record) {
            $text .= $record['message']."\n".$this->flatten($record['context']);
        }

        return $text;
    }

    private function flatten(mixed $value): string
    {
        if ($value instanceof \Throwable) {
            $text = '';
            for ($e = $value; null !== $e; $e = $e->getPrevious()) {
                $text .= $e::class.': '.$e->getMessage()."\n".$e->getTraceAsString()."\n";
            }

            return $text;
        }
        if (\is_array($value)) {
            return implode("\n", array_map(fn (mixed $item): string => $this->flatten($item), $value))."\n".implode("\n", array_keys($value));
        }
        if (\is_object($value)) {
            return $value instanceof \Stringable ? (string) $value : $value::class;
        }

        return var_export($value, true);
    }
}
