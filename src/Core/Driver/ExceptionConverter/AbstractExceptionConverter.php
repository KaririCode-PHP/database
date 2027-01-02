<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Driver\ExceptionConverter;

use KaririCode\Database\Contract\ExceptionConverter;
use KaririCode\Database\Exception\ConfigurationException;
use KaririCode\Database\Exception\ConnectionException;
use KaririCode\Database\Exception\ConnectionFailedException;
use KaririCode\Database\Exception\ConnectionLostException;
use KaririCode\Database\Exception\ConstraintViolationException;
use KaririCode\Database\Exception\CredentialsRejectedException;
use KaririCode\Database\Exception\DatabaseException;
use KaririCode\Database\Exception\DeadlockException;
use KaririCode\Database\Exception\ExecutionFailedException;
use KaririCode\Database\Exception\ForeignKeyViolationException;
use KaririCode\Database\Exception\InvalidStatementException;
use KaririCode\Database\Exception\NotNullViolationException;
use KaririCode\Database\Exception\ParameterMismatchException;
use KaririCode\Database\Exception\UniqueViolationException;

/**
 * Turns a driver error into the package exception a caller can act on:
 * retry a deadlock, report a unique violation, fix the credentials. The
 * vendor code is tried first, because MySQL reports unique, foreign-key
 * and not-null violations all under the generic SQLSTATE 23000; the
 * SQLSTATE class (08 connection, 23 integrity, 28 authorization,
 * 40 rollback, 42 syntax or access rule) and HY093, by which PDO refuses
 * a wrong number of parameters, come next, and anything else is an
 * execute failure (6039).
 *
 * Preconditions: none; any \Throwable is accepted and a non-PDO error is
 * an execute failure. The SQL text is accepted for subclasses and never
 * reaches a message (E-047).
 *
 * Thread-safety: stateless.
 *
 * Side effects: none; the driver error stays on getPrevious().
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Driver\ExceptionConverter\AbstractExceptionConverter;
 * use KaririCode\Database\Exception\DatabaseException;
 * use KaririCode\Database\Exception\LockTimeoutException;
 *
 * $converter = new class extends AbstractExceptionConverter {
 *     protected function convertFromVendorCode(Throwable $exception, ?string $sql): ?DatabaseException
 *     {
 *         return str_contains($exception->getMessage(), 'throttled')
 *             ? LockTimeoutException::whileWaiting($exception)
 *             : null;   // the SQLSTATE class decides
 *     }
 * };
 *
 * assert($converter->convert(new PDOException('write throttled'))->getCode() === 6036);
 * assert($converter->convert(new RuntimeException('boom'))->getCode() === 6039);
 * ```
 *
 * References: ADR-004 (semantic exception conversion); SPEC-001 §3.1 and
 * §12 (codes).
 *
 * @see https://www.postgresql.org/docs/current/errcodes-appendix.html
 *
 * @api
 */
abstract class AbstractExceptionConverter implements ExceptionConverter
{
    #[\Override]
    public function convert(\Throwable $exception, ?string $sql = null): DatabaseException
    {
        if ($exception instanceof \PDOException) {
            $sqlState = $exception->getCode();

            // The vendor code first: on MySQL, SQLSTATE 23000 is generic and would
            // hide 1062 (unique) behind "constraint violation".
            return $this->convertFromVendorCode($exception, $sql)
                ?? $this->convertFromSqlState(sqlState: (string) $sqlState, previous: $exception, sql: $sql)
                ?? ExecutionFailedException::inDriver($exception);
        }

        return ExecutionFailedException::inDriver($exception);
    }

    /**
     * Converts an error raised while opening the connection. Only
     * configuration and connection outcomes make sense there: a lost
     * connection is a failed one, and an error with no connection meaning
     * (a SQLite file that cannot be opened is SQLSTATE HY000) becomes
     * ConnectionFailedException (6010), so RetryMiddleware sees one class.
     */
    public function convertConnectFailure(\Throwable $exception): DatabaseException
    {
        $converted = $this->convertFromConnectMessage($exception) ?? $this->convert($exception);

        if ($converted instanceof ConfigurationException) {
            return $converted;
        }

        return $converted instanceof ConnectionException && !$converted instanceof ConnectionLostException
            ? $converted
            : ConnectionFailedException::toServer($exception);
    }

    protected function convertFromSqlState(string $sqlState, \Throwable $previous, ?string $sql): ?DatabaseException
    {
        $class = substr($sqlState, 0, 2);

        return match ($class) {
            '08' => ConnectionFailedException::toServer($previous),
            '28' => CredentialsRejectedException::byServer($previous),
            '23' => $this->convertIntegrityViolation($sqlState, $previous),
            '40' => DeadlockException::brokenByServer($previous),
            '42' => InvalidStatementException::refusedByServer($previous),
            'HY' => $sqlState === 'HY093' ? ParameterMismatchException::withPlaceholders($previous) : null,
            default => null,
        };
    }

    protected function convertIntegrityViolation(string $sqlState, \Throwable $previous): DatabaseException
    {
        return match ($sqlState) {
            '23505' => UniqueViolationException::byStatement($previous),
            '23503' => ForeignKeyViolationException::byStatement($previous),
            '23502' => NotNullViolationException::byStatement($previous),
            default => ConstraintViolationException::byStatement($previous),
        };
    }

    /**
     * Drivers whose connect errors carry no specific code (libpq reports
     * every refused connection as SQLSTATE 08006) read the message here.
     */
    protected function convertFromConnectMessage(\Throwable $exception): ?DatabaseException
    {
        return null;
    }

    abstract protected function convertFromVendorCode(\Throwable $exception, ?string $sql): ?DatabaseException;
}
