<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * The database server is full: it takes no more connections until another
 * session ends. A later attempt may succeed, so a retry policy may try
 * again.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Runtime, code 6015. It implements ConnectionException, so a catch of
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
 * use KaririCode\Database\Core\Driver\ExceptionConverter\PostgreSqlExceptionConverter;
 * use KaririCode\Database\Exception\TooManyConnectionsException;
 *
 * $full = new PDOException('FATAL: sorry, too many clients already');
 *
 * $refused = (new PostgreSqlExceptionConverter())->convertConnectFailure($full);
 *
 * assert($refused instanceof TooManyConnectionsException);
 * assert($refused->getPrevious() === $full);
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-004; SPEC-001 §12 (code 6015).
 *
 * @see https://www.postgresql.org/docs/current/errcodes-appendix.html
 * @since 6.0.0
 *
 * @api
 */
final class TooManyConnectionsException extends \RuntimeException implements ConnectionException
{
    private function __construct(?\Throwable $previous)
    {
        parent::__construct(message: '[DB_6015] The database server refused the connection: too many connections.', code: 6015, previous: $previous);
    }

    public static function onServer(?\Throwable $previous = null): self
    {
        return new self($previous);
    }
}
