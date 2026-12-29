<?php

declare(strict_types=1);

namespace KaririCode\Database\Enum;

/**
 * How a bound value travels to the driver: NULL, integer, string, binary
 * (a LOB), boolean or ASCII string. PdoStatement maps each to a
 * PDO::PARAM_* constant; the values are what the $types arrays of
 * Connection hold.
 *
 * Preconditions: ASCII binds as a string; an unknown value binds as a
 * string too.
 *
 * Thread-safety: an enum; immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Enum\ParameterType;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 *
 * $stored = $connection->executeQuery(
 *     'SELECT typeof(?), typeof(?)',
 *     ['42', '42'],
 *     [ParameterType::INTEGER->value, ParameterType::STRING->value],
 * )->fetchNumeric();
 *
 * assert($stored === ['integer', 'text']);
 * ```
 *
 * References: SPEC-001 §2.4.
 *
 * @see https://www.php.net/manual/en/pdo.constants.php
 *
 * @api
 */
enum ParameterType: int
{
    case NULL = 0;
    case INTEGER = 1;
    case STRING = 2;
    case BINARY = 3;
    case BOOLEAN = 5;
    case ASCII = 17;
}
