<?php

declare(strict_types=1);

namespace KaririCode\Database\ValueObject;

use KaririCode\Database\Enum\ReferentialAction;

/**
 * One foreign key as a schema inspector read it: name, local columns, the
 * referenced table and columns, and the update and delete actions.
 *
 * Preconditions: local and foreign columns are in key order and pair up
 * by position. On SQLite a key that names no column refers to a primary
 * key; when that table has none, foreignColumns is empty.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Core\Schema\SqliteSchemaInspector;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * $connection->executeStatement('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
 * $connection->executeStatement('CREATE TABLE items (order_id INTEGER REFERENCES orders (id))');
 *
 * [$key] = (new SqliteSchemaInspector($connection))->listTableForeignKeys('items');
 *
 * assert($key->foreignTable === 'orders');
 * assert(array_combine($key->localColumns, $key->foreignColumns) === ['order_id' => 'id']);
 * ```
 *
 * References: ADR-008; SPEC-001 §2.1.
 *
 * @see https://www.postgresql.org/docs/current/ddl-constraints.html#DDL-CONSTRAINTS-FK
 *
 * @api
 */
final readonly class ForeignKeyMetadata
{
    /**
     * @param array<int, string> $localColumns
     * @param array<int, string> $foreignColumns
     */
    public function __construct(
        public string $name,
        public array $localColumns,
        public string $foreignTable,
        public array $foreignColumns,
        public ReferentialAction $onUpdate = ReferentialAction::NoAction,
        public ReferentialAction $onDelete = ReferentialAction::NoAction,
    ) {}
}
