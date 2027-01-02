<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Query;

use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Contract\QueryBuilder;
use KaririCode\Database\Contract\Result;
use KaririCode\Database\Enum\ParameterType;
use KaririCode\Database\Enum\UnionType;
use KaririCode\Database\Exception\InvalidBuilderStateException;
use KaririCode\Database\Exception\ParameterMismatchException;

/**
 * The QueryBuilder of DefaultConnection: writes the SQL of each statement
 * kind, keeps the parameters and runs the statement on its connection.
 * Named parameters are :dcValue1, :dcValue2...; values() binds the INSERT
 * values to its "?" placeholders; a bulk insert takes the union of the
 * columns of every row (a missing column is NULL) and splits the rows so
 * no statement passes the platform's placeholder limit. Beside other
 * conditions, one that would not stay whole gets parentheses; any other
 * keeps its text.
 *
 * Preconditions: those of QueryBuilder. Table and column names are written
 * unquoted, except in a bulk insert, which quotes them through the
 * platform. values() replaces the parameters set before it. Each builder
 * numbers its named parameters from 1, so those of a builder given to
 * with(), union() or addUnion() are created on the builder that runs. On
 * SQLite a parameter that nobody set is NULL, without an error.
 *
 * Thread-safety: mutable; one builder per statement.
 *
 * Side effects: executeQuery() and executeStatement() run SQL; a bulk
 * insert runs one statement per chunk and returns the sum of their row
 * counts.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * $connection->executeStatement('CREATE TABLE readings (sensor INTEGER, value REAL, flag TEXT)');
 *
 * $inserted = $connection->createQueryBuilder()->insert('readings')->bulkValues([
 *     ['sensor' => 1, 'value' => 20.5],
 *     ['sensor' => 2, 'value' => 19.0, 'flag' => 'late'],   // the first row gets flag NULL
 * ])->executeStatement();
 *
 * $query = $connection->createQueryBuilder()->select('sensor')->from('readings');
 * $query->where('value > ' . $query->createNamedParameter(20));
 *
 * assert($inserted === 2);
 * assert($query->sql() === 'SELECT sensor FROM readings WHERE value > :dcValue1');
 * assert($query->executeQuery()->fetchFirstColumn() === [1]);
 * ```
 *
 * References: ADR-009 (builder in the DBAL); ADR-012 (bulk insert,
 * GAP-DB-05); SPEC-001 §5.
 *
 * @see https://www.sqlite.org/limits.html#max_variable_number
 *
 * @api
 */
final class SqlQueryBuilder implements QueryBuilder
{
    private string $type = 'SELECT';
    private string $table = '';
    private ?string $tableAlias = null;
    private bool $isDistinct = false;

    /** @var array<int, string> */
    private array $selectColumns = [];

    /** @var array<int, array{type: string, table: string, alias: string, condition: string}> */
    private array $joins = [];

    /** @var array<int, array{predicate: string, connector: string}> */
    private array $wheres = [];

    /** @var array<int, string> */
    private array $groupByColumns = [];

    /** @var array<int, array{predicate: string, connector: string}> */
    private array $havings = [];

    /** @var array<int, array{column: string, direction: string}> */
    private array $orderBys = [];

    private ?int $maxResults = null;
    private int $firstResult = 0;

    /** @var array<string, string> */
    private array $setClauses = [];

    /** @var array<string, mixed> */
    private array $insertValues = [];

    /** @var array<int, array<string, mixed>> */
    private array $bulkRows = [];

    /** @var array<int|string, mixed> */
    private array $parameters = [];

    /** @var array<int|string, int> */
    private array $parameterTypes = [];

    /** @var array<int, array{query: TakenQuery, type: UnionType}> the queries of a union that union() began */
    private array $unions = [];

    /** @var array<int, array{query: TakenQuery, type: UnionType}> those that addUnion() adds to the SELECT of the builder */
    private array $addedUnions = [];

    /** @var array<int, array{name: string, query: TakenQuery, recursive: bool}> */
    private array $ctes = [];

    private int $boundCounter = 0;

    /** How many parameters of inner builders got a name of this one. */
    private int $takenParameters = 0;

    public function __construct(
        private readonly Connection $connection,
    ) {}

    // ── SELECT ───────────────────────────────────────────────────────────

    #[\Override]
    public function select(string ...$columns): static
    {
        $this->type = 'SELECT';
        $this->selectColumns = $columns !== [] ? array_values($columns) : ['*'];

        return $this;
    }

    #[\Override]
    public function distinct(bool $flag = true): static
    {
        $this->isDistinct = $flag;

        return $this;
    }

    #[\Override]
    public function from(string $table, ?string $alias = null): static
    {
        $this->table = $table;
        $this->tableAlias = $alias;

        return $this;
    }

    // ── INSERT ───────────────────────────────────────────────────────────

    #[\Override]
    public function insert(string $table): static
    {
        $this->type = 'INSERT';
        $this->table = $table;

        return $this;
    }

    /**
     * @param array<string, mixed> $values
     */
    #[\Override]
    public function values(array $values): static
    {
        $this->insertValues = $values;
        // The values are the positional parameters of the "?" that buildInsert() writes;
        // they were once dropped, and the INSERT stored NULL.
        $this->parameters = array_values($values);
        $this->parameterTypes = [];
        $this->boundCounter = count($values);

        return $this;
    }

    #[\Override]
    public function bulkValues(array $rows): static
    {
        $this->bulkRows = $rows;

        return $this;
    }

    // ── UPDATE ───────────────────────────────────────────────────────────

    #[\Override]
    public function update(string $table, ?string $alias = null): static
    {
        $this->type = 'UPDATE';
        $this->table = $table;
        $this->tableAlias = $alias;

        return $this;
    }

    #[\Override]
    public function set(string $column, string $value): static
    {
        $this->setClauses[$column] = $value;

        return $this;
    }

    // ── DELETE ───────────────────────────────────────────────────────────

    #[\Override]
    public function delete(string $table, ?string $alias = null): static
    {
        $this->type = 'DELETE';
        $this->table = $table;
        $this->tableAlias = $alias;

        return $this;
    }

    // ── WHERE ────────────────────────────────────────────────────────────

    #[\Override]
    public function where(string $predicate): static
    {
        $this->wheres = [['predicate' => $predicate, 'connector' => '']];

        return $this;
    }

    #[\Override]
    public function andWhere(string $predicate): static
    {
        $this->wheres[] = ['predicate' => $predicate, 'connector' => 'AND'];

        return $this;
    }

    #[\Override]
    public function orWhere(string $predicate): static
    {
        $this->wheres[] = ['predicate' => $predicate, 'connector' => 'OR'];

        return $this;
    }

    // ── JOIN ─────────────────────────────────────────────────────────────

    #[\Override]
    public function innerJoin(string $fromAlias, string $table, string $alias, string $condition): static
    {
        $this->joins[] = ['type' => 'INNER JOIN', 'table' => $table, 'alias' => $alias, 'condition' => $condition];

        return $this;
    }

    #[\Override]
    public function leftJoin(string $fromAlias, string $table, string $alias, string $condition): static
    {
        $this->joins[] = ['type' => 'LEFT JOIN', 'table' => $table, 'alias' => $alias, 'condition' => $condition];

        return $this;
    }

    #[\Override]
    public function rightJoin(string $fromAlias, string $table, string $alias, string $condition): static
    {
        $this->joins[] = ['type' => 'RIGHT JOIN', 'table' => $table, 'alias' => $alias, 'condition' => $condition];

        return $this;
    }

    // ── GROUP BY / HAVING ────────────────────────────────────────────────

    #[\Override]
    public function groupBy(string ...$columns): static
    {
        $this->groupByColumns = array_values($columns);

        return $this;
    }

    #[\Override]
    public function addGroupBy(string ...$columns): static
    {
        $this->groupByColumns = [...$this->groupByColumns, ...array_values($columns)];

        return $this;
    }

    #[\Override]
    public function having(string $predicate): static
    {
        $this->havings = [['predicate' => $predicate, 'connector' => '']];

        return $this;
    }

    #[\Override]
    public function andHaving(string $predicate): static
    {
        $this->havings[] = ['predicate' => $predicate, 'connector' => 'AND'];

        return $this;
    }

    // ── ORDER BY / LIMIT ─────────────────────────────────────────────────

    #[\Override]
    public function orderBy(string $column, string $direction = 'ASC'): static
    {
        $this->orderBys = [['column' => $column, 'direction' => $direction]];

        return $this;
    }

    #[\Override]
    public function addOrderBy(string $column, string $direction = 'ASC'): static
    {
        $this->orderBys[] = ['column' => $column, 'direction' => $direction];

        return $this;
    }

    #[\Override]
    public function setMaxResults(?int $limit): static
    {
        // SQLite reads a negative number as no limit, and below as no offset.
        if ($limit !== null && $limit < 0) {
            throw InvalidBuilderStateException::negativeRowCount();
        }

        $this->maxResults = $limit;

        return $this;
    }

    #[\Override]
    public function setFirstResult(int $offset): static
    {
        if ($offset < 0) {
            throw InvalidBuilderStateException::negativeRowCount();
        }

        $this->firstResult = $offset;

        return $this;
    }

    // ── Parameters ───────────────────────────────────────────────────────

    #[\Override]
    public function setParameter(int|string $key, mixed $value, ?int $type = null): static
    {
        $this->parameters[$key] = $value;

        if ($type !== null) {
            $this->parameterTypes[$key] = $type;
        }

        return $this;
    }

    // ── UNION ────────────────────────────────────────────────────────────

    #[\Override]
    public function union(string|QueryBuilder $query): static
    {
        $this->type = 'UNION';
        $this->unions = [['query' => $this->taken($query), 'type' => UnionType::Distinct]];

        return $this;
    }

    #[\Override]
    public function addUnion(string|QueryBuilder $query, UnionType $type = UnionType::Distinct): static
    {
        $added = ['query' => $this->taken($query), 'type' => $type];

        if ($this->type === 'UNION') {
            $this->unions[] = $added;
        } else {
            $this->addedUnions[] = $added;
        }

        return $this;
    }

    // ── CTE (Common Table Expressions) ───────────────────────────────────

    #[\Override]
    public function with(string $name, string|QueryBuilder $query, bool $recursive = false): static
    {
        $this->ctes[] = ['name' => $name, 'query' => $this->taken($query), 'recursive' => $recursive];

        return $this;
    }

    private function taken(string|QueryBuilder $query): TakenQuery
    {
        $version = $this->connection->platform->version;
        $taken = TakenQuery::of(query: $query, names: $this->takenParameters, backslashEscapes: $version->isMySQL() || $version->isMariaDb());
        $this->takenParameters += count($taken->parameters);

        return $taken;
    }

    /** @return list<TakenQuery> the queries of other builders in the statement, in its order */
    private function takenQueries(): array
    {
        $unions = match ($this->type) {
            'UNION' => $this->unions,
            'SELECT' => $this->addedUnions,
            default => [],
        };

        return [...array_column($this->ctes, 'query'), ...array_column($unions, 'query')];
    }

    // ── Named/Positional Parameters ──────────────────────────────────────

    #[\Override]
    public function createNamedParameter(mixed $value, ?int $type = null, ?string $placeHolder = null): string
    {
        if ($placeHolder === null) {
            $this->boundCounter++;
            $placeHolder = ':dcValue' . $this->boundCounter;
        }

        $this->setParameter(key: $placeHolder, value: $value, type: $type);

        return $placeHolder;
    }

    #[\Override]
    public function createPositionalParameter(mixed $value, ?int $type = null): string
    {
        // A 0-based key (post-increment), as Doctrine DBAL 4.2 does: PDO binds the
        // integer key N to the (N+1)-th "?" of the SQL. A pre-increment shifts every
        // parameter by one position.
        $this->setParameter(key: $this->boundCounter, value: $value, type: $type);
        $this->boundCounter++;

        return '?';
    }

    #[\Override]
    public function sql(): string
    {
        $sql = match ($this->type) {
            'SELECT' => $this->buildSelect(),
            'INSERT' => $this->buildInsert(),
            'UPDATE' => $this->buildUpdate(),
            'DELETE' => $this->buildDelete(),
            'UNION' => $this->buildUnion(),
            default => throw InvalidBuilderStateException::withoutStatement(),
        };

        return $this->prependCte($sql);
    }

    #[\Override]
    public function parameters(): array
    {
        $taken = array_merge(...array_map(static fn(TakenQuery $query): array => $query->parameters, $this->takenQueries()));

        // PDO takes "?" or names, never both in one statement, and those of the inner builders are names.
        if ($taken !== [] && array_any(array_keys($this->parameters), static fn(int|string $key): bool => is_int($key))) {
            throw ParameterMismatchException::withPlaceholders();
        }

        return $this->parameters + $taken;
    }

    #[\Override]
    public function parameterTypes(): array
    {
        return $this->parameterTypes + array_merge(...array_map(static fn(TakenQuery $query): array => $query->types, $this->takenQueries()));
    }

    // ── Execution ────────────────────────────────────────────────────────

    #[\Override]
    public function executeQuery(): Result
    {
        return $this->connection->executeQuery(
            sql: $this->sql(),
            params: $this->parameters(),
            types: $this->parameterTypes(),
        );
    }

    #[\Override]
    public function executeStatement(): int
    {
        if ($this->type === 'INSERT' && !empty($this->bulkRows)) {
            return $this->executeBulkInsert();
        }

        return $this->connection->executeStatement(
            sql: $this->sql(),
            params: $this->parameters(),
            types: $this->parameterTypes(),
        );
    }

    // ── SQL Builders ─────────────────────────────────────────────────────

    private function buildSelect(): string
    {
        $platform = $this->connection->platform;
        $columns = implode(', ', $this->selectColumns);
        $distinct = $this->isDistinct ? 'DISTINCT ' : '';
        $from = match (true) {
            $this->tableAlias !== null => " FROM {$this->table} {$this->tableAlias}",
            $this->table !== '' => " FROM {$this->table}",
            default => '',
        };

        $sql = "SELECT {$distinct}{$columns}{$from}";
        $sql .= $this->buildJoins();
        $sql .= $this->buildWhere();
        $sql .= $this->buildGroupBy();
        $sql .= $this->buildHaving();
        if ($this->addedUnions !== []) {
            // A builder without select() and from() has no SELECT of its own: the first added query begins the union.
            $sql = self::unionOf($this->selectColumns === [] && $this->table === '' ? '' : $sql, $this->addedUnions);
        }
        $sql .= $this->buildOrderBy();

        return $platform->getLimitSql(query: $sql, limit: $this->maxResults, offset: $this->firstResult ?: null);
    }

    private function buildUnion(): string
    {
        $sql = self::unionOf('', $this->unions);
        $sql .= $this->buildOrderBy();

        $platform = $this->connection->platform;

        return $platform->getLimitSql(query: $sql, limit: $this->maxResults, offset: $this->firstResult ?: null);
    }

    /**
     * @param string $sql the query before the others, or '' when the first of them begins
     * @param array<int, array{query: TakenQuery, type: UnionType}> $others
     */
    private static function unionOf(string $sql, array $others): string
    {
        foreach ($others as $other) {
            if ($sql !== '') {
                $sql .= $other['type'] === UnionType::All ? ' UNION ALL ' : ' UNION ';
            }

            $sql .= $other['query']->sql;
        }

        return $sql;
    }

    private function prependCte(string $sql): string
    {
        if (empty($this->ctes)) {
            return $sql;
        }

        $hasRecursive = false;
        $cteParts = [];

        foreach ($this->ctes as $cte) {
            if ($cte['recursive']) {
                $hasRecursive = true;
            }

            $cteParts[] = "{$cte['name']} AS ({$cte['query']->sql})";
        }

        $keyword = $hasRecursive ? 'WITH RECURSIVE' : 'WITH';

        return $keyword . ' ' . implode(', ', $cteParts) . ' ' . $sql;
    }

    private function buildInsert(): string
    {
        if (!empty($this->bulkRows)) {
            return $this->connection->platform->getBulkInsertSql(table: $this->table, columns: $this->bulkColumns(), rowCount: count($this->bulkRows));
        }

        $columns = array_keys($this->insertValues);
        $placeholders = array_fill(0, count($columns), '?');

        return sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->table,
            implode(', ', $columns),
            implode(', ', $placeholders),
        );
    }

    private function buildUpdate(): string
    {
        $sets = [];
        foreach ($this->setClauses as $column => $value) {
            $sets[] = "{$column} = {$value}";
        }

        $sql = "UPDATE {$this->changedTable()} SET " . implode(', ', $sets);
        $sql .= $this->buildWhere();

        return $sql;
    }

    private function buildDelete(): string
    {
        $sql = "DELETE FROM {$this->changedTable()}";
        $sql .= $this->buildWhere();

        return $sql;
    }

    /** SQLite reads the alias of an update or a delete only after AS, which every other server reads too. */
    private function changedTable(): string
    {
        return $this->tableAlias === null ? $this->table : "{$this->table} AS {$this->tableAlias}";
    }

    // ── Clause Builders ──────────────────────────────────────────────────

    private function buildJoins(): string
    {
        if (empty($this->joins)) {
            return '';
        }

        $parts = [];
        foreach ($this->joins as $join) {
            $parts[] = " {$join['type']} {$join['table']} {$join['alias']} ON {$join['condition']}";
        }

        return implode('', $parts);
    }

    private function buildWhere(): string
    {
        return $this->wheres === [] ? '' : ' WHERE ' . self::joined($this->wheres);
    }

    /**
     * A predicate alone keeps its text; beside others each one stays whole.
     *
     * @param array<int, array{predicate: string, connector: string}> $predicates
     */
    private static function joined(array $predicates): string
    {
        $sql = self::inOrder($predicates);
        if (count($predicates) === 1 || !WholePredicate::mayComeApart($sql)) {
            return $sql;
        }

        foreach ($predicates as $i => $part) {
            $predicates[$i]['predicate'] = WholePredicate::of($part['predicate']);
        }

        return self::inOrder($predicates);
    }

    /** @param array<int, array{predicate: string, connector: string}> $predicates in the order of the calls */
    private static function inOrder(array $predicates): string
    {
        $sql = '';
        foreach ($predicates as $i => $part) {
            $sql .= $i === 0 ? $part['predicate'] : " {$part['connector']} {$part['predicate']}";
        }

        return $sql;
    }

    private function buildGroupBy(): string
    {
        if (empty($this->groupByColumns)) {
            return '';
        }

        return ' GROUP BY ' . implode(', ', $this->groupByColumns);
    }

    private function buildHaving(): string
    {
        return $this->havings === [] ? '' : ' HAVING ' . self::joined($this->havings);
    }

    private function buildOrderBy(): string
    {
        if (empty($this->orderBys)) {
            return '';
        }

        $parts = array_map(
            fn(array $o) => "{$o['column']} {$o['direction']}",
            $this->orderBys,
        );

        return ' ORDER BY ' . implode(', ', $parts);
    }

    // ── Bulk Insert ──────────────────────────────────────────────────────

    private function executeBulkInsert(): int
    {
        $platform = $this->connection->platform;
        $columns = $this->bulkColumns();
        $colCount = count($columns);
        $maxPlaceholders = $platform->maxPlaceholders();
        $maxRowsPerChunk = max((int) floor($maxPlaceholders / max($colCount, 1)), 1);
        $chunks = array_chunk($this->bulkRows, $maxRowsPerChunk);

        $totalAffected = 0;

        foreach ($chunks as $chunk) {
            $sql = $platform->getBulkInsertSql(table: $this->table, columns: $columns, rowCount: count($chunk));
            $params = array_merge(...array_map(
                static fn(array $row): array => array_map(static fn(string $col): mixed => $row[$col] ?? null, $columns),
                $chunk,
            ));

            $types = array_map(static fn(mixed $value): int => ParameterType::BOOLEAN->value, array_filter($params, is_bool(...)));
            $totalAffected += $this->connection->executeStatement(sql: $sql, params: $params, types: $types);
        }

        return $totalAffected;
    }

    /**
     * The union of the keys of every row, in the order they appear: the keys of
     * the first row alone silently dropped what only the later rows carried.
     *
     * @return list<string>
     */
    private function bulkColumns(): array
    {
        $columns = [];
        foreach ($this->bulkRows as $row) {
            foreach (array_keys($row) as $column) {
                $columns[$column] = true;
            }
        }

        return array_map(strval(...), array_keys($columns));
    }
}
