<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * A schema tool needs a column that its table does not have. The
 * inspectors of this package answer false or an empty list instead; the
 * class is for the schema tools built on it.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6101. It implements SchemaException, so a catch of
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
 * use KaririCode\Database\Exception\ColumnNotFoundException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * $connection->executeStatement('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
 * $names = array_column((new SqliteSchemaInspector($connection))->listTableColumns('orders'), 'name');
 * try {
 *     in_array('total', $names, true) || throw ColumnNotFoundException::inTable();
 * } catch (ColumnNotFoundException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($names === ['id']);
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-008; SPEC-001 §12 (code 6101).
 *
 * @see https://www.rfc-editor.org/rfc/rfc9110
 * @since 6.0.0
 *
 * @api
 */
final class ColumnNotFoundException extends \RuntimeException implements SchemaException
{
    private function __construct()
    {
        parent::__construct(message: '[DB_6101] The requested column does not exist.', code: 6101);
    }

    public static function inTable(): self
    {
        return new self();
    }
}
