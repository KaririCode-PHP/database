<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Runtime;

/**
 * Another session held a lock for longer than the server waits, as MySQL,
 * MariaDB and SQLite report it. A later attempt may succeed, so a retry
 * policy says yes.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Runtime, code 6036. It implements QueryException, so a catch of that
 * name takes it.
 *
 * Preconditions: none; instances come only from the named constructor (the
 * constructor is private).
 *
 * Thread-safety: immutable after construction.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Driver\ExceptionConverter\SqliteExceptionConverter;
 * use KaririCode\Database\Core\Resilience\TransientFailureRetryPolicy;
 * use KaririCode\Database\Exception\LockTimeoutException;
 *
 * $busy = new PDOException('database is locked');
 * $busy->errorInfo = ['HY000', 5, 'database is locked'];
 *
 * $timeout = (new SqliteExceptionConverter())->convert($busy);
 *
 * assert($timeout instanceof LockTimeoutException);
 * assert((new TransientFailureRetryPolicy())->shouldRetry($timeout, attempt: 1));
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-004; SPEC-001 §12 (code 6036).
 *
 * @see https://www.sqlite.org/rescode.html
 * @since 6.0.0
 *
 * @api
 */
final class LockTimeoutException extends \RuntimeException implements QueryException, Runtime
{
    use CarriesSqlState;

    private function __construct(?\Throwable $previous)
    {
        parent::__construct(message: '[DB_6036] Lock wait timeout exceeded.', code: 6036, previous: $previous);
        $this->sqlState = self::sqlStateOf($previous);
    }

    public static function whileWaiting(?\Throwable $previous = null): self
    {
        return new self($previous);
    }
}
