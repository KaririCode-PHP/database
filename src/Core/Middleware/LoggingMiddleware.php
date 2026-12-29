<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Middleware;

use KaririCode\Database\Contract\Driver;
use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Contract\Middleware;
use KaririCode\Database\Contract\Result;
use KaririCode\Database\Contract\Statement;
use KaririCode\Database\Exception\DatabaseException;
use KaririCode\Database\ValueObject\ConnectionParams;
use Psr\Log\LoggerInterface;

/**
 * Logs the connect (driver, host, port, database, duration) at info level,
 * a failed one at error level with its exception, and each statement that
 * ran (SQL, parameter count, duration) at debug level through a PSR-3
 * logger. A statement that fails leaves no record, and neither do begin,
 * commit and rollback: its exception and the PSR-14 events tell of them.
 *
 * Preconditions: the SQL is logged as written, so it must not embed
 * secrets; parameter values are never logged, only how many there were.
 *
 * Thread-safety: stateless; safe to share.
 *
 * Side effects: writes log records.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Core\Middleware\LoggingMiddleware;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 * use Psr\Log\AbstractLogger;
 *
 * $logger = new class extends AbstractLogger {
 *     public array $messages = [];
 *
 *     public function log($level, string|Stringable $message, array $context = []): void
 *     {
 *         $this->messages[] = "{$level}: {$message}";
 *     }
 * };
 *
 * $factory = new ConnectionFactory([new LoggingMiddleware($logger)]);
 * $factory->createConnection(new ConnectionParams(driver: 'pdo_sqlite'))->executeQuery('SELECT 1');
 *
 * assert($logger->messages === [
 *     'info: Database connection established.',
 *     'debug: Statement executed.',
 * ]);
 * ```
 *
 * References: ADR-002 (middleware order: outermost); SPEC-001 §2.1.
 *
 * @see https://www.php-fig.org/psr/psr-3/
 *
 * @api
 */
final class LoggingMiddleware implements Middleware
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    #[\Override]
    public function wrap(Driver $driver): Driver
    {
        return new class ($driver, $this->logger) implements Driver {
            public function __construct(
                private readonly Driver $inner,
                private readonly LoggerInterface $logger,
            ) {}

            #[\Override]
            public function connect(ConnectionParams $params): DriverConnection
            {
                $server = ['driver' => $params->driver, 'host' => $params->host, 'port' => $params->port, 'database' => $params->database];
                $start = hrtime(true);

                try {
                    $conn = $this->inner->connect($params);
                } catch (DatabaseException $e) {
                    $this->logger->error('Database connection failed.', [...$server, 'duration_ms' => (hrtime(true) - $start) / 1_000_000, 'exception' => $e]);

                    throw $e;
                }

                $this->logger->info('Database connection established.', [...$server, 'duration_ms' => (hrtime(true) - $start) / 1_000_000]);

                return new class ($conn, $this->logger) implements DriverConnection {
                    public function __construct(
                        private readonly DriverConnection $inner,
                        private readonly LoggerInterface $logger,
                    ) {}

                    #[\Override]
                    public function prepare(string $sql): Statement
                    {
                        return new class (inner: $this->inner->prepare($sql), sql: $sql, logger: $this->logger) implements Statement {
                            /** @var array<int|string, true> */
                            private array $boundParams = [];

                            public function __construct(
                                private readonly Statement $inner,
                                private readonly string $sql,
                                private readonly LoggerInterface $logger,
                            ) {}

                            #[\Override]
                            public function bindValue(int|string $param, mixed $value, int $type = 2): void
                            {
                                $this->boundParams[$param] = true; // the count only: values never reach the log
                                $this->inner->bindValue(param: $param, value: $value, type: $type);
                            }

                            /**
                             * @param array<int|string, mixed> $params
                             */
                            #[\Override]
                            public function execute(?array $params = null): Result
                            {
                                $start = hrtime(true);
                                $result = $this->inner->execute($params);
                                $ms = (hrtime(true) - $start) / 1_000_000;
                                $this->logger->debug('Statement executed.', ['sql' => $this->sql, 'parameter_count' => count($params ?? $this->boundParams), 'duration_ms' => $ms]);

                                return $result;
                            }
                        };
                    }

                    #[\Override]
                    public function exec(string $sql): int
                    {
                        $start = hrtime(true);
                        $result = $this->inner->exec($sql);
                        $ms = (hrtime(true) - $start) / 1_000_000;
                        $this->logger->debug('Statement executed.', ['sql' => $sql, 'parameter_count' => 0, 'duration_ms' => $ms]);

                        return $result;
                    }

                    #[\Override]
                    public function lastInsertId(?string $name = null): string
                    {
                        return $this->inner->lastInsertId($name);
                    }

                    #[\Override]
                    public function beginTransaction(): void
                    {
                        $this->inner->beginTransaction();
                    }
                    #[\Override]
                    public function commit(): void
                    {
                        $this->inner->commit();
                    }
                    #[\Override]
                    public function rollBack(): void
                    {
                        $this->inner->rollBack();
                    }
                    #[\Override]
                    public function nativeConnection(): object
                    {
                        return $this->inner->nativeConnection();
                    }
                };
            }
        };
    }
}
