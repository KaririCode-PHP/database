<?php

declare(strict_types=1);

namespace KaririCode\Database\Contract;

use KaririCode\Database\ValueObject\ConnectionParams;

/**
 * Opens a driver-level session from ConnectionParams. There is one
 * implementation per PHP database extension, and it is the unit a
 * Middleware decorates.
 *
 * Preconditions: the params name the driver the implementation serves.
 *
 * Thread-safety: implementations are stateless.
 *
 * Side effects: connect() opens a session; a refused connection arrives as
 * ConfigurationException or ConnectionException. A driver applies the TLS
 * the params ask for or refuses to connect; it never falls back to plain
 * text (ADR-018).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Contract\Driver;
 * use KaririCode\Database\Contract\DriverConnection;
 * use KaririCode\Database\Core\Driver\PdoSqliteDriver;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $open = static fn(Driver $driver): DriverConnection
 *     => $driver->connect(new ConnectionParams(driver: 'pdo_sqlite'));
 *
 * $session = $open(new PdoSqliteDriver());
 *
 * assert($session->prepare('SELECT 40 + 2')->execute()->fetchOne() === 42);
 * ```
 *
 * References: ADR-001 (two layers); ADR-002 (middleware); SPEC-001 §3.
 *
 * @see https://www.php.net/manual/en/book.pdo.php
 *
 * @api
 */
interface Driver
{
    public function connect(ConnectionParams $params): DriverConnection;
}
