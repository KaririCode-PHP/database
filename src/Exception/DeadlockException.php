<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Runtime;

/**
 * The server ended the transaction to break a deadlock, or because
 * PostgreSQL could not put it in an order with the others. The whole
 * transaction may succeed when it runs again, so a retry policy says yes;
 * a statement alone may not.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Runtime, code 6035. It implements QueryException, so a catch of that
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
 * use KaririCode\Database\Core\Driver\ExceptionConverter\MySqlExceptionConverter;
 * use KaririCode\Database\Core\Resilience\TransientFailureRetryPolicy;
 * use KaririCode\Database\Exception\DeadlockException;
 *
 * $error = new PDOException('Deadlock found when trying to get lock');
 * $error->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
 *
 * $deadlock = (new MySqlExceptionConverter())->convert($error);
 *
 * assert($deadlock instanceof DeadlockException);
 * assert((new TransientFailureRetryPolicy())->shouldRetry($deadlock, attempt: 1));
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-004, ADR-005; SPEC-001 §12 (code
 * 6035).
 *
 * @see https://dev.mysql.com/doc/refman/8.4/en/innodb-error-handling.html
 * @since 6.0.0
 *
 * @api
 */
final class DeadlockException extends \RuntimeException implements QueryException, Runtime
{
    use CarriesSqlState;

    private function __construct(?\Throwable $previous)
    {
        parent::__construct(message: '[DB_6035] The transaction was chosen as a deadlock victim.', code: 6035, previous: $previous);
        $this->sqlState = self::sqlStateOf($previous);
    }

    public static function brokenByServer(?\Throwable $previous = null): self
    {
        return new self($previous);
    }
}
