<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Runtime;

/**
 * The driver could not prepare the statement and threw nothing, because
 * PDO runs in a silent mode. In the default mode the error of the driver
 * says more, and another class stands for it.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Runtime, code 6038. It implements QueryException, so a catch of that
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
 * use KaririCode\Database\Exception\PreparationFailedException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $silent = new ConnectionParams('pdo_sqlite', driverOptions: [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
 * $connection = (new ConnectionFactory())->createConnection($silent);
 * try {
 *     $connection->executeQuery('SELECT * FROM missing_table');
 * } catch (PreparationFailedException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->getCode() === 6038);
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-004; SPEC-001 §12 (code 6038).
 *
 * @see https://www.php.net/manual/en/pdo.error-handling.php
 * @since 6.0.0
 *
 * @api
 */
final class PreparationFailedException extends \RuntimeException implements QueryException, Runtime
{
    use CarriesSqlState;

    private function __construct(?\Throwable $previous)
    {
        parent::__construct(message: '[DB_6038] The statement could not be prepared.', code: 6038, previous: $previous);
        $this->sqlState = self::sqlStateOf($previous);
    }

    public static function inDriver(?\Throwable $previous = null): self
    {
        return new self($previous);
    }
}
