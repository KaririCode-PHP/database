<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Runtime;

/**
 * A row lacks a value that its table requires.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Runtime, code 6034. It implements QueryException, so a catch of that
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
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Exception\NotNullViolationException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * $connection->executeStatement('CREATE TABLE users (email TEXT NOT NULL)');
 * try {
 *     $connection->insert('users', ['email' => null]);
 * } catch (NotNullViolationException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->sqlState === '23000');
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-004; SPEC-001 §12 (code 6034).
 *
 * @see https://www.postgresql.org/docs/current/errcodes-appendix.html
 * @since 6.0.0
 *
 * @api
 */
final class NotNullViolationException extends \RuntimeException implements QueryException, Runtime
{
    use CarriesSqlState;

    private function __construct(?\Throwable $previous)
    {
        parent::__construct(message: '[DB_6034] A NOT NULL constraint was violated.', code: 6034, previous: $previous);
        $this->sqlState = self::sqlStateOf($previous);
    }

    public static function byStatement(?\Throwable $previous = null): self
    {
        return new self($previous);
    }
}
