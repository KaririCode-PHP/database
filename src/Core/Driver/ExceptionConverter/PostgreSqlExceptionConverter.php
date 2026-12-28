<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Driver\ExceptionConverter;

use KaririCode\Database\Exception\ConfigurationException;
use KaririCode\Database\Exception\ConnectionException;
use KaririCode\Database\Exception\DatabaseException;
use KaririCode\Database\Exception\QueryException;

/**
 * PostgreSQL error conversion. Statement errors carry the full SQLSTATE
 * (23505 unique, 23503 foreign key, 40P01 deadlock, 42P01 unknown table).
 * libpq reports every refused connection as 08006, so at connect time the
 * server message decides between wrong credentials, an unknown database
 * and a full server. A missing parameter is 08P01, a protocol violation,
 * which the message tells from a broken connection.
 *
 * Preconditions: the messages are matched in English, the server's
 * default lc_messages; with translated messages a refused connection and
 * a missing parameter are connectionFailed (6010).
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Driver\ExceptionConverter\PostgreSqlExceptionConverter;
 * use KaririCode\Database\Exception\ConfigurationException;
 *
 * $refused = new PDOException('FATAL: password authentication failed for user "app"');
 *
 * $converted = (new PostgreSqlExceptionConverter())->convertConnectFailure($refused);
 *
 * assert($converted instanceof ConfigurationException && $converted->getCode() === 6012);
 * ```
 *
 * References: ADR-004; SPEC-001 §3.1.
 *
 * @see https://www.postgresql.org/docs/current/errcodes-appendix.html
 *
 * @api
 */
final class PostgreSqlExceptionConverter extends AbstractExceptionConverter
{
    /**
     * Two states of class 08 need a rule of their own, which the class alone
     * would call a failed connection: 08006 is a lost one after the connect,
     * and 08P01 a missing parameter. The other SQLSTATEs PostgreSQL reports
     * (23505, 40P01, 28P01, 42P01) fall in the classes the base converter
     * maps.
     */
    #[\Override]
    protected function convertFromVendorCode(\Throwable $exception, ?string $sql): ?DatabaseException
    {
        return match ($exception instanceof \PDOException ? $exception->getCode() : null) {
            '08006' => ConnectionException::connectionLost($exception),
            '08P01' => str_contains($exception->getMessage(), 'bind message supplies') ? QueryException::invalidParameterCount($exception) : null,
            default => null,
        };
    }

    #[\Override]
    protected function convertFromConnectMessage(\Throwable $exception): ?DatabaseException
    {
        $message = $exception->getMessage();

        return match (true) {
            str_contains($message, 'password authentication failed') => ConfigurationException::authenticationFailed($exception),
            preg_match('/database ".*" does not exist/', $message) === 1 => ConfigurationException::databaseNotFound($exception),
            str_contains($message, 'too many clients') => ConnectionException::tooManyConnections($exception),
            default => null,
        };
    }
}
