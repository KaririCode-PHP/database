<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * A schema tool needs a table that does not exist. The inspectors of this
 * package answer false or an empty list instead; the class is for the
 * schema tools built on it.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6100. It implements SchemaException, so a catch of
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
 * use KaririCode\Database\Core\Schema\SqliteSchemaInspector;
 * use KaririCode\Database\Exception\TableNotFoundException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * $inspector = new SqliteSchemaInspector($connection);
 * try {
 *     $inspector->tableExists('orders') || throw TableNotFoundException::inSchema();
 * } catch (TableNotFoundException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->getCode() === 6100);
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-008; SPEC-001 §12 (code 6100).
 *
 * @see https://www.rfc-editor.org/rfc/rfc9110
 * @since 6.0.0
 *
 * @api
 */
final class TableNotFoundException extends \RuntimeException implements SchemaException
{
    private function __construct()
    {
        parent::__construct(message: '[DB_6100] The requested table does not exist.', code: 6100);
    }

    public static function inSchema(): self
    {
        return new self();
    }
}
