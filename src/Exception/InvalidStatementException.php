<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * The server refuses the statement itself: a syntax error, a table or a
 * column that it does not have, or a right that the account lacks. Only a
 * change of the statement, of the schema or of the rights helps. SQLite
 * gives these no code of their own, so there they are
 * ExecutionFailedException.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6030. It implements QueryException, so a catch of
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
 * use KaririCode\Database\Exception\InvalidStatementException;
 *
 * $unknownTable = new class ('relation "orders" does not exist') extends PDOException {
 *     protected $code = '42P01';
 * };
 *
 * $refused = (new PostgreSqlExceptionConverter())->convert($unknownTable);
 *
 * assert($refused instanceof InvalidStatementException);
 * assert($refused->sqlState === '42P01');
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-004; SPEC-001 §12 (code 6030).
 *
 * @see https://www.postgresql.org/docs/current/errcodes-appendix.html
 * @since 6.0.0
 *
 * @api
 */
final class InvalidStatementException extends \RuntimeException implements QueryException, Configuration
{
    use CarriesSqlState;

    private function __construct(?\Throwable $previous)
    {
        parent::__construct(message: '[DB_6030] The statement has a syntax error or violates an access rule.', code: 6030, previous: $previous);
        $this->sqlState = self::sqlStateOf($previous);
    }

    public static function refusedByServer(?\Throwable $previous = null): self
    {
        return new self($previous);
    }
}
