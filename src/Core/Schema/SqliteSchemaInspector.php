<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Schema;

use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Contract\SchemaInspector;
use KaririCode\Database\Enum\ReferentialAction;
use KaririCode\Database\ValueObject\ColumnMetadata;
use KaririCode\Database\ValueObject\ForeignKeyMetadata;
use KaririCode\Database\ValueObject\IndexMetadata;
use KaririCode\Database\Core\Type\ScalarValue;
use KaririCode\Database\ValueObject\ResultRow;

/**
 * Reads tables, columns, indexes and foreign keys of a SQLite database
 * through the pragma table-valued functions, with the table name bound as
 * a parameter, never written into the SQL. Defaults come back as values:
 * 'open' without quotes, an explicit NULL as null. A foreign key that names
 * no column has those of the primary key that it refers to. When there is
 * none, it has no foreign column, and SQLite cannot check the key either.
 *
 * Preconditions: SQLite has no schemas, so $schema is ignored; a lower- or
 * upper-case INTEGER PRIMARY KEY is the rowid and reads as auto-increment.
 *
 * Thread-safety: holds a connection; not safe to share.
 *
 * Side effects: runs catalog queries.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Core\Schema\SqliteSchemaInspector;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * $connection->executeStatement(
 *     "CREATE TABLE orders (id INTEGER PRIMARY KEY, status TEXT NOT NULL DEFAULT 'open')",
 * );
 * $inspector = new SqliteSchemaInspector($connection);
 * [, $status] = $inspector->listTableColumns('orders');
 *
 * assert($inspector->listTableNames() === ['orders']);
 * assert($status->name === 'status' && $status->default === 'open' && !$status->nullable);
 * ```
 *
 * References: ADR-008; SPEC-001 §2.1.
 *
 * @see https://www.sqlite.org/pragma.html#pragfunc
 *
 * @api
 */
final class SqliteSchemaInspector implements SchemaInspector
{
    /** The column number that pragma_index_info() gives to a part that is an expression. */
    private const int AN_EXPRESSION = -2;

    public function __construct(
        private readonly Connection $connection,
    ) {}

    #[\Override]
    public function listTableNames(?string $schema = null): array
    {
        $result = $this->connection->executeQuery(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' ORDER BY name",
        );

        return array_map(static fn(mixed $name): string => ScalarValue::asString($name, 'string'), $result->fetchFirstColumn());
    }

    #[\Override]
    public function listTableColumns(string $table, ?string $schema = null): array
    {
        // pragma_*() takes a bound parameter. Generated columns are hidden (2 or 3); 1 is for a column of a virtual
        // table that SELECT * leaves out too.
        $result = $this->connection->executeQuery(sql: 'SELECT * FROM pragma_table_xinfo(?) WHERE hidden <> 1', params: [$table]);
        $columns = [];

        foreach ($result->iterateAssociative() as $values) {
            $row = new ResultRow($values);
            $columns[] = new ColumnMetadata(
                name: $row->string('name'),
                type: $row->string('type'),
                nullable: $row->int('notnull') === 0,
                default: self::literalDefault($row->nullableString('dflt_value')),
                autoIncrement: $row->int('pk') > 0 && strtoupper($row->string('type')) === 'INTEGER',
            );
        }

        return $columns;
    }

    #[\Override]
    public function listTableIndexes(string $table, ?string $schema = null): array
    {
        // The pragmas name the columns; what an expression and a condition say is only in the statement.
        $result = $this->connection->executeQuery(
            sql: "SELECT list.name, list.\"unique\", list.origin, master.sql FROM pragma_index_list(?) AS list
                  LEFT JOIN sqlite_master AS master ON master.type = 'index' AND master.name = list.name ORDER BY list.seq",
            params: [$table],
        );
        $indexes = [];

        foreach ($result->iterateAssociative() as $values) {
            $index = new ResultRow($values);
            $name = $index->string('name');
            $statement = SqliteIndexStatement::of($index->nullableString('sql') ?? '');
            $columns = [];
            $expressions = [];

            foreach ($this->connection->executeQuery(sql: 'SELECT name, cid FROM pragma_index_info(?)', params: [$name])->iterateAssociative() as $values) {
                $part = new ResultRow($values);

                if ($part->int('cid') === self::AN_EXPRESSION) {
                    $expressions[count($columns)] = $statement->parts[count($columns)] ?? '';
                }

                $columns[] = $part->string('name');
            }

            $indexes[] = new IndexMetadata(
                name: $name,
                columns: $columns,
                unique: $index->int('unique') === 1,
                primary: $index->string('origin') === 'pk',
                condition: $statement->condition,
                expressions: $expressions,
            );
        }

        return $indexes;
    }

    #[\Override]
    public function listTableForeignKeys(string $table, ?string $schema = null): array
    {
        $result = $this->connection->executeQuery(sql: 'SELECT * FROM pragma_foreign_key_list(?)', params: [$table]);
        $grouped = [];

        foreach ($result->iterateAssociative() as $values) {
            $row = new ResultRow($values);
            $id = $row->int('id');
            $grouped[$id] ??= ['localColumns' => [], 'foreignTable' => $row->string('table'), 'foreignColumns' => [], 'onUpdate' => $row->string('on_update'), 'onDelete' => $row->string('on_delete')];
            $grouped[$id]['localColumns'][] = $row->string('from');
            // REFERENCES names every column of the key or none.
            $column = $row->nullableString('to');
            if ($column !== null) {
                $grouped[$id]['foreignColumns'][] = $column;
            }
        }

        $keys = [];
        foreach ($grouped as $id => $data) {
            $keys[] = new ForeignKeyMetadata(
                name: "fk_{$table}_{$id}",
                localColumns: $data['localColumns'],
                foreignTable: $data['foreignTable'],
                foreignColumns: $data['foreignColumns'] === [] ? $this->primaryKeyColumns($data['foreignTable']) : $data['foreignColumns'],
                onUpdate: ReferentialAction::tryFrom($data['onUpdate']) ?? ReferentialAction::NoAction,
                onDelete: ReferentialAction::tryFrom($data['onDelete']) ?? ReferentialAction::NoAction,
            );
        }

        return $keys;
    }

    #[\Override]
    public function tableExists(string $table, ?string $schema = null): bool
    {
        $result = $this->connection->executeQuery(
            "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1",
            [$table],
        );

        return $result->fetchOne() !== false;
    }

    /** @return array<int, string> in the order of the key, which need not be that of the table */
    private function primaryKeyColumns(string $table): array
    {
        $result = $this->connection->executeQuery(sql: 'SELECT name FROM pragma_table_info(?) WHERE pk > 0 ORDER BY pk', params: [$table]);

        return array_map(static fn(mixed $name): string => ScalarValue::asString($name, 'string'), $result->fetchFirstColumn());
    }

    /**
     * PRAGMA table_info gives the default as written in the DDL: 'open'
     * with its quotes, NULL for an explicit NULL default. The literal is
     * returned bare, as MySQL reports it; expressions stay as written, also
     * one between two literals, as in 'a' || 'b'.
     */
    private static function literalDefault(?string $default): ?string
    {
        if ($default === null || strtoupper($default) === 'NULL') {
            return null;
        }

        return preg_match("/\\A'((?:[^']++|'')*+)'\\z/", $default, $literal) === 1 ? str_replace("''", "'", $literal[1]) : $default;
    }
}
