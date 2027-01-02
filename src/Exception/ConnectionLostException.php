<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * The session with the database server is gone: the server closed it, or
 * the network cut it. The caller needs a new connection, and what was not
 * committed is lost. A session lost during COMMIT does not say whether the
 * transaction is stored, so whoever repeats the work checks first.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Runtime, code 6011. It implements ConnectionException, so a catch of
 * that name takes it.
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
 * use KaririCode\Database\Exception\ConnectionLostException;
 *
 * $gone = new PDOException('MySQL server has gone away');
 * $gone->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];
 *
 * $lost = (new MySqlExceptionConverter())->convert($gone);
 *
 * assert($lost instanceof ConnectionLostException);
 * assert((new TransientFailureRetryPolicy())->shouldRetry($lost, attempt: 1));
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-004, ADR-005; SPEC-001 §12 (code
 * 6011).
 *
 * @see https://dev.mysql.com/doc/mysql-errors/8.4/en/server-error-reference.html
 * @since 6.0.0
 *
 * @api
 */
final class ConnectionLostException extends \RuntimeException implements ConnectionException
{
    private function __construct(?\Throwable $previous)
    {
        parent::__construct(message: '[DB_6011] The connection to the database server was lost.', code: 6011, previous: $previous);
    }

    public static function toServer(?\Throwable $previous = null): self
    {
        return new self($previous);
    }
}
