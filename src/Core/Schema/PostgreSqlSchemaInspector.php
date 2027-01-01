<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Schema;

use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Contract\SchemaInspector;
use KaririCode\Database\Enum\ReferentialAction;
use KaririCode\Database\Core\Platform\PostgreSqlName;
use KaririCode\Database\Core\Type\ScalarValue;
use KaririCode\Database\ValueObject\ColumnMetadata;
use KaririCode\Database\ValueObject\ForeignKeyMetadata;
use KaririCode\Database\ValueObject\IndexMetadata;
use KaririCode\Database\ValueObject\ResultRow;

/**
 * Reads tables, columns, indexes and foreign keys of a PostgreSQL schema
 * from information_schema and pg_catalog. A literal default
 * ('open'::character varying) comes back as its value; nextval(),
 * functions and numbers stay as the server wrote them, and a column with a
 * sequence or identity is auto-increment.
 *
 * Preconditions: $schema defaults to current_schema(), the first schema of
 * the search path, so after TenancyMiddleware it is the tenant's. One of
 * more than 63 bytes, which the server would cut, is refused
 * (ConfigurationException 6013).
 *
 * Thread-safety: holds a connection; not safe to share.
 *
 * Side effects: runs catalog queries.
 *
 * Example:
 *
 * ```php
 * // illustrative: needs a running PostgreSQL server
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Core\Schema\PostgreSqlSchemaInspector;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(
 *     new ConnectionParams('pdo_pgsql', host: 'db', port: 5432, database: 'shop', username: 'app'),
 * );
 * $inspector = new PostgreSqlSchemaInspector($connection);
 *
 * if ($inspector->tableExists('orders', 'billing')) {
 *     $indexes = $inspector->listTableIndexes('orders', 'billing');
 * }
 * ```
 *
 * References: ADR-008; ADR-019; SPEC-001 §2.1 and §3.3.
 *
 * @see https://www.postgresql.org/docs/current/catalogs.html
 *
 * @api
 */
final class PostgreSqlSchemaInspector implements SchemaInspector
{
    public function __construct(
        private readonly Connection $connection,
    ) {}

    #[\Override]
    public function listTableNames(?string $schema = null): array
    {
        $schemaName = $this->schemaName($schema);
        $result = $this->connection->executeQuery(
            "SELECT tablename FROM pg_tables WHERE schemaname = ? ORDER BY tablename",
            [$schemaName],
        );

        return array_map(static fn(mixed $name): string => ScalarValue::asString($name, 'string'), $result->fetchFirstColumn());
    }

    #[\Override]
    public function listTableColumns(string $table, ?string $schema = null): array
    {
        $schemaName = $this->schemaName($schema);
        $result = $this->connection->executeQuery(
            "SELECT column_name, data_type, character_maximum_length, is_nullable,
                    column_default, is_identity,
                    col_description((quote_ident(?) || '.' || quote_ident(?))::regclass, ordinal_position) as comment
             FROM information_schema.columns
             WHERE table_schema = ? AND table_name = ?
             ORDER BY ordinal_position",
            [$schemaName, $table, $schemaName, $table],
        );

        $columns = [];
        foreach ($result->iterateAssociative() as $values) {
            $row = new ResultRow($values);
            $default = $row->nullableString('column_default');
            $columns[] = new ColumnMetadata(
                name: $row->string('column_name'),
                type: $row->string('data_type'),
                length: $row->nullableInt('character_maximum_length'),
                nullable: $row->string('is_nullable') === 'YES',
                default: self::literalDefault($default),
                autoIncrement: str_contains($default ?? '', 'nextval') || $row->string('is_identity') === 'YES',
                comment: $row->nullableString('comment'),
            );
        }

        return $columns;
    }

    #[\Override]
    public function listTableIndexes(string $table, ?string $schema = null): array
    {
        $schemaName = $this->schemaName($schema);
        $result = $this->connection->executeQuery(
            // indkey holds the parts in the order of the index: 0 for an expression, which has no
            // row in pg_attribute, and after the first indnkeyatts the columns of INCLUDE.
            'SELECT i.relname AS index_name, a.attname AS column_name,
                    ix.indisunique AS is_unique, ix.indisprimary AS is_primary,
                    part.place > ix.indnkeyatts AS is_included,
                    pg_get_expr(ix.indpred, ix.indrelid) AS condition,
                    CASE WHEN part.attnum = 0 THEN pg_get_indexdef(ix.indexrelid, part.place::int, true) END AS expression
             FROM pg_index ix
             JOIN pg_class t ON t.oid = ix.indrelid
             JOIN pg_class i ON i.oid = ix.indexrelid
             JOIN pg_namespace n ON n.oid = t.relnamespace
             CROSS JOIN LATERAL unnest(ix.indkey) WITH ORDINALITY AS part (attnum, place)
             LEFT JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = part.attnum
             WHERE n.nspname = ? AND t.relname = ?
             ORDER BY i.relname, part.place',
            [$schemaName, $table],
        );

        $grouped = [];
        foreach ($result->iterateAssociative() as $values) {
            $row = new ResultRow($values);
            $name = $row->string('index_name');
            $grouped[$name] ??= ['name' => $name, 'columns' => [], 'unique' => $row->bool('is_unique'), 'primary' => $row->bool('is_primary'), 'condition' => $row->nullableString('condition'), 'expressions' => [], 'included' => []];

            if ($row->bool('is_included')) {
                $grouped[$name]['included'][] = $row->string('column_name');

                continue;
            }

            $expression = $row->nullableString('expression');
            if ($expression !== null) {
                $grouped[$name]['expressions'][count($grouped[$name]['columns'])] = $expression;
            }

            $grouped[$name]['columns'][] = $row->string('column_name');
        }

        return array_map(static fn(array $index): IndexMetadata => new IndexMetadata(...$index), array_values($grouped));
    }

    #[\Override]
    public function listTableForeignKeys(string $table, ?string $schema = null): array
    {
        $schemaName = $this->schemaName($schema);
        $result = $this->connection->executeQuery(
            // constraint_column_usage has no position: joining through it crossed the columns
            // of a composite key (x, x, y, y). position_in_unique_constraint links each local
            // column to the column of the referenced key at the same position.
            'SELECT kcu.constraint_name, kcu.column_name, fk.table_name AS foreign_table,
                    fk.column_name AS foreign_column, rc.update_rule, rc.delete_rule
             FROM information_schema.referential_constraints rc
             JOIN information_schema.key_column_usage kcu
               ON kcu.constraint_schema = rc.constraint_schema AND kcu.constraint_name = rc.constraint_name
             JOIN information_schema.key_column_usage fk
               ON fk.constraint_schema = rc.unique_constraint_schema AND fk.constraint_name = rc.unique_constraint_name
              AND fk.ordinal_position = kcu.position_in_unique_constraint
             WHERE kcu.table_schema = ? AND kcu.table_name = ?
             ORDER BY kcu.constraint_name, kcu.ordinal_position',
            [$schemaName, $table],
        );

        $grouped = [];
        foreach ($result->iterateAssociative() as $values) {
            $row = new ResultRow($values);
            $name = $row->string('constraint_name');
            $grouped[$name] ??= ['name' => $name, 'localColumns' => [], 'foreignTable' => $row->string('foreign_table'), 'foreignColumns' => [], 'onUpdate' => $row->string('update_rule'), 'onDelete' => $row->string('delete_rule')];
            $grouped[$name]['localColumns'][] = $row->string('column_name');
            $grouped[$name]['foreignColumns'][] = $row->string('foreign_column');
        }

        $keys = [];
        foreach ($grouped as $data) {
            $keys[] = new ForeignKeyMetadata(
                name: $data['name'],
                localColumns: $data['localColumns'],
                foreignTable: $data['foreignTable'],
                foreignColumns: $data['foreignColumns'],
                onUpdate: ReferentialAction::tryFrom($data['onUpdate']) ?? ReferentialAction::NoAction,
                onDelete: ReferentialAction::tryFrom($data['onDelete']) ?? ReferentialAction::NoAction,
            );
        }

        return $keys;
    }

    #[\Override]
    public function tableExists(string $table, ?string $schema = null): bool
    {
        $schemaName = $this->schemaName($schema);
        $result = $this->connection->executeQuery(
            "SELECT 1 FROM pg_tables WHERE schemaname = ? AND tablename = ? LIMIT 1",
            [$schemaName, $table],
        );

        return $result->fetchOne() !== false;
    }

    /**
     * column_default is an expression: a literal comes as 'open'::character
     * varying and an explicit NULL default as NULL::text. The literal is
     * returned bare, as MySQL reports it; other expressions (nextval(),
     * now(), numbers) stay as written.
     */
    private static function literalDefault(?string $default): ?string
    {
        if ($default === null || str_starts_with($default, 'NULL::')) {
            return null;
        }

        return preg_match("/\\A'(.*)'::[a-z ]+(?:\\[\\])?\\z/s", $default, $literal) === 1 ? str_replace("''", "'", $literal[1]) : $default;
    }

    /** By default the first schema of the search_path: with TenancyMiddleware it is the tenant's, not 'public'. */
    private function schemaName(?string $schema): string
    {
        return $schema === null
            ? ScalarValue::asString($this->connection->executeQuery('SELECT current_schema()')->fetchOne(), 'string')
            : PostgreSqlName::whole($schema);
    }
}
