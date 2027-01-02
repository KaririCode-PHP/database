<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * The schema inspector of MySQL does not know which database to read: the
 * connection has none selected, and the call names none.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6102. It implements QueryException, so a catch of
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
 * use KaririCode\Contract\Exception\Configuration;
 * use KaririCode\Database\Exception\IntrospectionFailedException;
 *
 * // MySqlSchemaInspector throws it on a server, so the named constructor stands in for it
 * $refused = IntrospectionFailedException::withoutDatabase();
 *
 * assert($refused instanceof Configuration);
 * assert($refused->getCode() === 6102);
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-008; SPEC-001 §12 (code 6102).
 *
 * @see https://dev.mysql.com/doc/refman/8.4/en/information-functions.html#function_database
 * @since 6.0.0
 *
 * @api
 */
final class IntrospectionFailedException extends \RuntimeException implements QueryException, Configuration
{
    use CarriesSqlState;

    private function __construct()
    {
        parent::__construct(message: '[DB_6102] The connection has no database selected: name the schema, or configure a database.', code: 6102);
        $this->sqlState = null;
    }

    public static function withoutDatabase(): self
    {
        return new self();
    }
}
