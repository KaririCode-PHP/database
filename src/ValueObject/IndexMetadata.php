<?php

declare(strict_types=1);

namespace KaririCode\Database\ValueObject;

/**
 * One index as a schema inspector read it: name, columns in index order,
 * and whether it is unique or the primary key.
 *
 * Preconditions: a primary key is also unique. SQLite reports the index
 * behind a PRIMARY KEY or UNIQUE constraint (sqlite_autoindex_*) as
 * primary. A part of an index that is an expression, such as lower(email),
 * has no column name: columns holds an empty string in its place. The
 * columns that PostgreSQL only stores with an index (INCLUDE) are left out.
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
 * $connection->executeStatement('CREATE TABLE users (email TEXT, city TEXT)');
 * $connection->executeStatement('CREATE UNIQUE INDEX users_email ON users (email)');
 *
 * [$index] = (new SqliteSchemaInspector($connection))->listTableIndexes('users');
 *
 * assert($index->name === 'users_email' && $index->columns === ['email']);
 * assert($index->unique && !$index->primary);
 * ```
 *
 * References: ADR-008; SPEC-001 §2.1.
 *
 * @see https://www.sqlite.org/fileformat2.html#intschema
 *
 * @api
 */
final readonly class IndexMetadata
{
    /** @param array<int, string> $columns */
    public function __construct(
        public string $name,
        public array $columns,
        public bool $unique = false,
        public bool $primary = false,
    ) {}
}
