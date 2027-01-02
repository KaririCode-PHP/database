<?php

declare(strict_types=1);

namespace KaririCode\Database\Contract;

use KaririCode\Database\Enum\UnionType;

/**
 * Composes SELECT, INSERT, UPDATE and DELETE statements clause by clause
 * (joins, grouping, unions, CTEs, pagination, bulk inserts) and runs them
 * on the connection that created it, with values as bound parameters.
 *
 * Preconditions: predicates, columns, table names, sort directions and the
 * second argument of set() are SQL written in code, not request input;
 * values go through setParameter(), createNamedParameter(), values() or
 * bulkValues(), as in set('name', $qb->createNamedParameter($name)). A
 * builder serves one statement. with(), union() and addUnion() take the SQL
 * of another builder and none of its parameters: create them on the builder
 * that runs, as in $inner->where('id > ' . $qb->createNamedParameter(7)).
 *
 * Conditions: where() starts them, and andWhere() and orWhere() add to them
 * in the order of the calls. SQL reads AND before OR, so
 * where('a')->orWhere('b')->andWhere('c') means a OR (b AND c); for the
 * other meaning put both in one: where('a OR b')->andWhere('c'). Each one
 * applies as a whole: one with an OR, XOR or || of its own gets parentheses
 * beside others. having() and andHaving() work the same way.
 *
 * Unions: union() begins one with the query that it gets, whatever select()
 * said, and addUnion() adds a query to it. Without union() it adds to the
 * SELECT of this builder, or begins the union when there is none. The order
 * and the limit are those of the whole union.
 *
 * Thread-safety: mutable; one per statement.
 *
 * Side effects: executeQuery() and executeStatement() run SQL; the other
 * methods change the builder.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())
 *     ->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
 * $connection->executeStatement('CREATE TABLE users (name TEXT, status TEXT)');
 * $connection->insert('users', ['name' => 'Ana', 'status' => 'active']);
 * $connection->insert('users', ['name' => 'Bruno', 'status' => 'blocked']);
 *
 * $qb = $connection->createQueryBuilder();
 * $names = $qb->select('name')->from('users')
 *     ->where('status = ' . $qb->createNamedParameter('active'))
 *     ->setMaxResults(20)
 *     ->executeQuery()->fetchFirstColumn();
 *
 * assert($names === ['Ana']);
 * ```
 *
 * References: ADR-009 (builder in the DBAL); ADR-012 (bulk insert);
 * SPEC-001 §5.
 *
 * @see https://www.php.net/manual/en/pdo.prepared-statements.php
 *
 * @api
 */
interface QueryBuilder
{
    // ── SELECT ───────────────────────────────────────────────────────────

    public function select(string ...$columns): static;

    public function distinct(bool $flag = true): static;

    public function from(string $table, ?string $alias = null): static;

    // ── INSERT ───────────────────────────────────────────────────────────

    public function insert(string $table): static;

    /**
     * @param array<string, mixed> $values
     */
    public function values(array $values): static;

    /** @param array<int, array<string, mixed>> $rows */
    public function bulkValues(array $rows): static;

    // ── UPDATE ───────────────────────────────────────────────────────────

    public function update(string $table, ?string $alias = null): static;

    public function set(string $column, string $value): static;

    // ── DELETE ───────────────────────────────────────────────────────────

    /** With an alias the statement needs MySQL 8.0.16 or MariaDB 11.6: an older server refuses it (InvalidStatementException). */
    public function delete(string $table, ?string $alias = null): static;

    // ── WHERE ────────────────────────────────────────────────────────────

    public function where(string $predicate): static;

    public function andWhere(string $predicate): static;

    public function orWhere(string $predicate): static;

    // ── JOIN ─────────────────────────────────────────────────────────────

    public function innerJoin(string $fromAlias, string $table, string $alias, string $condition): static;

    public function leftJoin(string $fromAlias, string $table, string $alias, string $condition): static;

    public function rightJoin(string $fromAlias, string $table, string $alias, string $condition): static;

    // ── GROUP BY / HAVING ────────────────────────────────────────────────

    public function groupBy(string ...$columns): static;

    public function addGroupBy(string ...$columns): static;

    public function having(string $predicate): static;

    public function andHaving(string $predicate): static;

    // ── ORDER BY / LIMIT ─────────────────────────────────────────────────

    public function orderBy(string $column, string $direction = 'ASC'): static;

    public function addOrderBy(string $column, string $direction = 'ASC'): static;

    public function setMaxResults(?int $limit): static;

    public function setFirstResult(int $offset): static;

    // ── UNION ────────────────────────────────────────────────────────────

    public function union(string|self $query): static;

    public function addUnion(string|self $query, UnionType $type = UnionType::Distinct): static;

    // ── CTE (Common Table Expressions) ───────────────────────────────────

    public function with(string $name, string|self $query, bool $recursive = false): static;

    // ── Parameters ───────────────────────────────────────────────────────

    public function setParameter(int|string $key, mixed $value, ?int $type = null): static;

    public function createNamedParameter(mixed $value, ?int $type = null, ?string $placeHolder = null): string;

    public function createPositionalParameter(mixed $value, ?int $type = null): string;

    public function sql(): string;

    /** @return array<int|string, mixed> */
    public function parameters(): array;

    /** @return array<int|string, int> */
    public function parameterTypes(): array;

    // ── Execution ────────────────────────────────────────────────────────

    public function executeQuery(): Result;

    public function executeStatement(): int;
}
