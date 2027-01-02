<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Driver\Pdo;

use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Contract\ExceptionConverter;
use KaririCode\Database\Contract\Statement;
use KaririCode\Database\Exception\ExecutionFailedException;
use KaririCode\Database\Exception\PreparationFailedException;

/**
 * The driver-level connection over one PDO handle: prepares, executes and
 * runs the native transaction calls, and is the boundary where a
 * PDOException becomes a package exception through the driver's
 * converter, so no layer above sees a raw driver error.
 *
 * Preconditions: the PDO handle is open and in ERRMODE_EXCEPTION, as the
 * three PDO drivers configure it. With another error mode every failure is
 * still an exception, of a class that says less: PreparationFailedException
 * (6038) or ExecutionFailedException (6039).
 *
 * Thread-safety: not safe to share; one PDO handle is one session.
 *
 * Side effects: every method talks to the database server (or the SQLite
 * file); beginTransaction(), commit() and rollBack() change the session's
 * transaction state.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Driver\ExceptionConverter\SqliteExceptionConverter;
 * use KaririCode\Database\Core\Driver\Pdo\PdoConnection;
 *
 * $session = new PdoConnection(new PDO('sqlite::memory:'), new SqliteExceptionConverter());
 * $session->exec('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT)');
 * $session->prepare('INSERT INTO products (name) VALUES (?)')->execute(['Keyboard']);
 *
 * assert($session->lastInsertId() === '1');
 * assert($session->nativeConnection() instanceof PDO);
 * ```
 *
 * References: ADR-001 (two-layer driver/connection); ADR-004 (conversion
 * at the driver boundary); SPEC-001 §3.
 *
 * @see https://www.php.net/manual/en/class.pdo.php
 *
 * @api
 */
final class PdoConnection implements DriverConnection
{
    public function __construct(
        private readonly \PDO $pdo,
        private readonly ExceptionConverter $converter,
    ) {}

    #[\Override]
    public function prepare(string $sql): Statement
    {
        try {
            $stmt = $this->pdo->prepare($sql);
        } catch (\PDOException $e) {
            throw $this->converter->convert($e, $sql);
        }

        if ($stmt === false) {
            SilentFailure::report(info: $this->pdo->errorInfo(), failure: PreparationFailedException::inDriver(), converter: $this->converter);
        }

        return new PdoStatement($stmt, $this->converter);
    }

    #[\Override]
    public function exec(string $sql): int
    {
        try {
            $result = $this->pdo->exec($sql);
        } catch (\PDOException $e) {
            throw $this->converter->convert($e, $sql);
        }

        if ($result === false) {
            SilentFailure::report(info: $this->pdo->errorInfo(), failure: ExecutionFailedException::inDriver(), converter: $this->converter);
        }

        return $result;
    }

    #[\Override]
    public function lastInsertId(?string $name = null): string
    {
        try {
            return self::insertId($this->pdo->lastInsertId($name));
        } catch (\PDOException $e) {
            throw $this->converter->convert($e);
        }
    }

    #[\Override]
    public function beginTransaction(): void
    {
        $this->transactionCall($this->pdo->beginTransaction(...));
    }

    #[\Override]
    public function commit(): void
    {
        $this->transactionCall($this->pdo->commit(...));
    }

    #[\Override]
    public function rollBack(): void
    {
        $this->transactionCall($this->pdo->rollBack(...));
    }

    #[\Override]
    public function nativeConnection(): \PDO
    {
        return $this->pdo;
    }

    /** @param \Closure(): bool $call */
    private function transactionCall(\Closure $call): void
    {
        try {
            $done = $call();
        } catch (\PDOException $e) {
            throw $this->converter->convert($e);
        }

        if (!$done) {
            SilentFailure::report(info: $this->pdo->errorInfo(), failure: ExecutionFailedException::inDriver(), converter: $this->converter);
        }
    }

    /** PDO::lastInsertId() returns false when the driver does not report the id. */
    private static function insertId(mixed $id): string
    {
        return is_string($id) ? $id : throw ExecutionFailedException::inDriver();
    }
}
