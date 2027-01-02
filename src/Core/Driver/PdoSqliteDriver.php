<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Driver;

use KaririCode\Database\Contract\Driver;
use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Core\Driver\ExceptionConverter\SqliteExceptionConverter;
use KaririCode\Database\Core\Driver\Pdo\PdoConnection;
use KaririCode\Database\Exception\ConnectionFailedException;
use KaririCode\Database\ValueObject\ConnectionParams;

/**
 * Opens SQLite databases through pdo_sqlite (Pdo\Sqlite on PHP 8.4): the
 * file named by the database parameter, or an in-memory database when it
 * is empty. Foreign keys are switched on, which SQLite leaves off by
 * default, and a file database uses write-ahead logging so readers do not
 * block the writer.
 *
 * Preconditions: the directory of a file database exists and is writable;
 * host, port, credentials and TLS options are ignored, since there is no
 * server.
 *
 * Thread-safety: stateless; each connect() opens a new handle, and two
 * handles on ":memory:" are two separate databases.
 *
 * Side effects: creates the file when it does not exist and switches it
 * to WAL, which adds the -wal and -shm files beside it. A file that cannot
 * be opened is ConnectionFailedException (6010).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Driver\PdoSqliteDriver;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $file = sys_get_temp_dir() . '/shop-' . bin2hex(random_bytes(4)) . '.db';
 *
 * $session = (new PdoSqliteDriver())
 *     ->connect(new ConnectionParams(driver: 'pdo_sqlite', database: $file));
 *
 * assert($session->prepare('PRAGMA journal_mode')->execute()->fetchOne() === 'wal');
 * assert($session->prepare('PRAGMA foreign_keys')->execute()->fetchOne() === 1);
 *
 * unset($session);
 * array_map(unlink(...), glob($file . '*') ?: []);
 * ```
 *
 * References: ADR-001; ADR-004; SPEC-001 §3.
 *
 * @see https://www.sqlite.org/wal.html
 *
 * @api
 */
final class PdoSqliteDriver implements Driver
{
    #[\Override]
    public function connect(ConnectionParams $params): DriverConnection
    {
        $path = $params->database ?: ':memory:';
        $dsn = "sqlite:{$path}";

        // array_replace() keeps the integer keys of the PDO attributes: the spread (...)
        // renumbered the user's options, which then landed on other attributes.
        $options = array_replace([
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ], $params->driverOptions);
        $converter = new SqliteExceptionConverter();

        try {
            $pdo = class_exists(\Pdo\Sqlite::class)
                ? new \Pdo\Sqlite($dsn, options: $options)
                : new \PDO($dsn, options: $options);

            if ($pdo->exec('PRAGMA journal_mode=WAL') === false || $pdo->exec('PRAGMA foreign_keys=ON') === false) {
                throw ConnectionFailedException::toServer();
            }

            return new PdoConnection($pdo, $converter);
        } catch (\PDOException $e) {
            throw $converter->convertConnectFailure($e);
        }
    }
}
