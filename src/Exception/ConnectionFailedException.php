<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * The database server cannot be reached, or the file of an SQLite database
 * cannot be opened. Usually transient, so a retry policy may try again.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Runtime, code 6010. It implements ConnectionException, so a catch of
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
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Exception\ConnectionFailedException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $params = new ConnectionParams('pdo_sqlite', database: '/no/such/directory/shop.db');
 * try {
 *     (new ConnectionFactory())->createConnection($params);
 * } catch (ConnectionFailedException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->getPrevious() instanceof PDOException);   // what the driver said
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-004; SPEC-001 §12 (code 6010).
 *
 * @see https://www.postgresql.org/docs/current/errcodes-appendix.html
 * @since 6.0.0
 *
 * @api
 */
final class ConnectionFailedException extends \RuntimeException implements ConnectionException
{
    private function __construct(?\Throwable $previous)
    {
        parent::__construct(message: '[DB_6010] Could not connect to the database server.', code: 6010, previous: $previous);
    }

    public static function toServer(?\Throwable $previous = null): self
    {
        return new self($previous);
    }
}
