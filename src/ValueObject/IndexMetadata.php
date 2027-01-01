<?php

declare(strict_types=1);

namespace KaririCode\Database\ValueObject;

/**
 * One index as a schema inspector read it: its name, its columns in the
 * order of the index, whether it is unique or the primary key, and for which
 * rows.
 *
 * Preconditions: a primary key is also unique. A part that is an
 * expression, such as lower(email), has no column name: columns holds an
 * empty string in its place, and expressions the text under the same key. An
 * index with a condition is unique for the rows that meet it only.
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
    /**
     * @param array<int, string> $columns in the order of the index; '' for a part that is an expression
     * @param ?string $condition of a partial index, without WHERE: the index holds, and is unique for, the rows that meet it
     * @param array<int, string> $expressions place in $columns => the expression, as the server writes it
     * @param array<int, string> $included the columns of INCLUDE, which the index holds and does not order by (PostgreSQL)
     */
    public function __construct(
        public string $name,
        public array $columns,
        public bool $unique = false,
        public bool $primary = false,
        public ?string $condition = null,
        public array $expressions = [],
        public array $included = [],
    ) {}
}
