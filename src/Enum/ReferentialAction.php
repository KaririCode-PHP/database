<?php

declare(strict_types=1);

namespace KaririCode\Database\Enum;

/**
 * What a foreign key does to referencing rows when the referenced row is
 * deleted or updated, as the schema inspectors read it from the catalog.
 *
 * Preconditions: the values are the SQL keywords; NoAction stands in when
 * a catalog reports none.
 *
 * Thread-safety: an enum; immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Core\Schema\SqliteSchemaInspector;
 * use KaririCode\Database\Enum\ReferentialAction;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * $connection->executeStatement('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
 * $connection->executeStatement(
 *     'CREATE TABLE items (order_id INTEGER REFERENCES orders (id) ON DELETE CASCADE)',
 * );
 *
 * [$key] = (new SqliteSchemaInspector($connection))->listTableForeignKeys('items');
 *
 * assert($key->onDelete === ReferentialAction::Cascade);
 * assert($key->onUpdate === ReferentialAction::NoAction);
 * ```
 *
 * References: ADR-008; SPEC-001 §2.4.
 *
 * @see https://www.postgresql.org/docs/current/ddl-constraints.html#DDL-CONSTRAINTS-FK
 *
 * @api
 */
enum ReferentialAction: string
{
    case Cascade = 'CASCADE';
    case SetNull = 'SET NULL';
    case SetDefault = 'SET DEFAULT';
    case Restrict = 'RESTRICT';
    case NoAction = 'NO ACTION';
}
