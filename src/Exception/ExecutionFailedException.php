<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Runtime;

/**
 * A statement failed for a reason that no other class names, or for which
 * the driver gives no code of its own, such as an unknown table on SQLite.
 * The error of the driver is on getPrevious().
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Runtime, code 6039. It implements QueryException, so a catch of that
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
 * use KaririCode\Database\Exception\ExecutionFailedException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * try {
 *     $connection->executeQuery('SELECT * FROM missing_table');
 * } catch (ExecutionFailedException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->sqlState === 'HY000');
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-004; SPEC-001 §12 (code 6039).
 *
 * @see https://www.sqlite.org/rescode.html
 * @since 6.0.0
 *
 * @api
 */
final class ExecutionFailedException extends \RuntimeException implements QueryException, Runtime
{
    use CarriesSqlState;

    private function __construct(?\Throwable $previous)
    {
        parent::__construct(message: '[DB_6039] The statement failed to execute.', code: 6039, previous: $previous);
        $this->sqlState = self::sqlStateOf($previous);
    }

    public static function inDriver(?\Throwable $previous = null): self
    {
        return new self($previous);
    }
}
