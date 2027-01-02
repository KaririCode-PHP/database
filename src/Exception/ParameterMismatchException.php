<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * The values of a statement do not match its placeholders: one too many,
 * one missing, or positional and named ones together. SQLite reads a
 * missing one as NULL, without an error.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6037. It implements QueryException, so a catch of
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
 * use KaririCode\Database\Exception\ParameterMismatchException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * try {
 *     $connection->executeQuery('SELECT ?', [1, 2]);
 * } catch (ParameterMismatchException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->getCode() === 6037);
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-004, ADR-009; SPEC-001 §12 (code
 * 6037).
 *
 * @see https://www.postgresql.org/docs/current/errcodes-appendix.html
 * @since 6.0.0
 *
 * @api
 */
final class ParameterMismatchException extends \RuntimeException implements QueryException, Configuration
{
    use CarriesSqlState;

    private function __construct(?\Throwable $previous)
    {
        parent::__construct(message: '[DB_6037] The bound parameters do not match the statement placeholders.', code: 6037, previous: $previous);
        $this->sqlState = self::sqlStateOf($previous);
    }

    public static function withPlaceholders(?\Throwable $previous = null): self
    {
        return new self($previous);
    }
}
