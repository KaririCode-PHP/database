<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Driver\ExceptionConverter;

use KaririCode\Database\Exception\ConnectionFailedException;
use KaririCode\Database\Exception\ConnectionLostException;
use KaririCode\Database\Exception\CredentialsRejectedException;
use KaririCode\Database\Exception\DatabaseException;
use KaririCode\Database\Exception\DatabaseNotFoundException;
use KaririCode\Database\Exception\DeadlockException;
use KaririCode\Database\Exception\ForeignKeyViolationException;
use KaririCode\Database\Exception\LockTimeoutException;
use KaririCode\Database\Exception\NotNullViolationException;
use KaririCode\Database\Exception\TooManyConnectionsException;
use KaririCode\Database\Exception\UniqueViolationException;

/**
 * MySQL and MariaDB error conversion. Both servers report integrity
 * violations under SQLSTATE 23000 and most connect errors under HY000, so
 * the vendor code in errorInfo[1] decides: 1045 and 1044 are credentials,
 * 1049 an unknown database, 1062 a duplicate key, 1213 a deadlock, 2002 a
 * refused connection, and 2006, 2013 and 4031, which MySQL 8 sends to a
 * session that was idle for too long, a lost one. 1020 is a row that changed
 * after the snapshot of the transaction: MariaDB rolls all of it back, as it
 * does for a deadlock, and the operation can be repeated.
 *
 * Preconditions: the PDOException carries errorInfo, which pdo_mysql
 * fills for connect and statement errors alike; without it the SQLSTATE
 * class decides.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Driver\ExceptionConverter\MySqlExceptionConverter;
 * use KaririCode\Database\Exception\UniqueViolationException;
 *
 * $error = new PDOException("Duplicate entry 'ana@example.com' for key 'users.email'");
 * $error->errorInfo = ['23000', 1062, 'Duplicate entry'];
 *
 * $converted = (new MySqlExceptionConverter())->convert($error);
 *
 * assert($converted instanceof UniqueViolationException);
 * assert($converted->getPrevious() === $error);
 * ```
 *
 * References: ADR-004; SPEC-001 §3.1.
 *
 * @see https://dev.mysql.com/doc/mysql-errors/8.4/en/server-error-reference.html
 *
 * @api
 */
final class MySqlExceptionConverter extends AbstractExceptionConverter
{
    #[\Override]
    protected function convertFromVendorCode(\Throwable $exception, ?string $sql): ?DatabaseException
    {
        $vendorCode = $exception instanceof \PDOException && isset($exception->errorInfo[1]) && is_int($exception->errorInfo[1]) ? $exception->errorInfo[1] : 0;
        $factory = $this->factories()[$vendorCode] ?? null;

        return $factory === null ? null : $factory($exception);
    }

    /**
     * MySQL error code => named constructor. A table instead of a match: each new
     * code is one line, with no branch added to the complexity (Spec V4.3.3 §13).
     *
     * @return array<int, \Closure(\Throwable): DatabaseException>
     */
    private function factories(): array
    {
        return [
            1020 => DeadlockException::brokenByServer(...),
            1040 => TooManyConnectionsException::onServer(...),
            1044 => CredentialsRejectedException::byServer(...),
            1045 => CredentialsRejectedException::byServer(...),
            1049 => DatabaseNotFoundException::onServer(...),
            1048 => NotNullViolationException::byStatement(...),
            1062 => UniqueViolationException::byStatement(...),
            1205 => LockTimeoutException::whileWaiting(...),
            1213 => DeadlockException::brokenByServer(...),
            1451 => ForeignKeyViolationException::byStatement(...),
            1452 => ForeignKeyViolationException::byStatement(...),
            2002 => ConnectionFailedException::toServer(...),
            2006 => ConnectionLostException::toServer(...),
            2013 => ConnectionLostException::toServer(...),
            4031 => ConnectionLostException::toServer(...),
        ];
    }
}
