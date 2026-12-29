<?php

declare(strict_types=1);

namespace KaririCode\Database\Contract;

use KaririCode\Database\Enum\TransactionIsolationLevel;
use KaririCode\Database\ValueObject\PlatformVersion;

/**
 * The SQL dialect of one vendor and version: identifier quoting, upsert
 * and bulk-insert SQL, isolation and advisory-lock statements, literals,
 * and what the server supports (savepoints, schemas, RETURNING, CTEs,
 * JSON), so no other class writes vendor SQL.
 *
 * Preconditions: names given to the SQL builders are table and column
 * names from code, escaped by quoteIdentifier(); values never pass through
 * the platform, they are bound. getSetSchemaPathSql() may get the name of
 * a tenant, so it refuses one that the server would take for another
 * (ConfigurationException 6013).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none; every method returns SQL text or a capability.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())
 *     ->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
 * $connection->executeStatement('CREATE TABLE stock (sku TEXT PRIMARY KEY, qty INTEGER)');
 *
 * $sql = $connection->platform->getUpsertSql('stock', ['sku', 'qty'], ['sku']);
 * $connection->executeStatement($sql, ['A-1', 5]);
 * $connection->executeStatement($sql, ['A-1', 8]);
 *
 * assert($connection->executeQuery('SELECT qty FROM stock')->fetchAllNumeric() === [[8]]);
 * ```
 *
 * References: ADR-003 (version-aware platforms); SPEC-001 §3.3 and §6.
 *
 * @see https://www.postgresql.org/docs/current/sql-insert.html#SQL-ON-CONFLICT
 *
 * @api
 */
interface Platform
{
    public PlatformVersion $version { get; }

    // ── Identifier Quoting ───────────────────────────────────────────────

    public function quoteIdentifier(string $identifier): string;

    // ── SQL Generation ───────────────────────────────────────────────────

    public function getLimitSql(string $query, ?int $limit, ?int $offset = null): string;

    public function currentTimestampSql(): string;

    /**
     * @param list<string> $columns
     * @param list<string> $conflictColumns
     */
    public function getUpsertSql(string $table, array $columns, array $conflictColumns): string;

    /**
     * @param list<string> $columns
     */
    public function getBulkInsertSql(string $table, array $columns, int $rowCount): string;

    /**
     * The SQL that sets the isolation level of the transactions that the session begins afterwards.
     *
     * @deprecated 5.1.0 Renamed transactionIsolationSql() in 6.0.0: a name that reads as a setter does not return a value (Specification 4.8.1 §18, E-089; ADR-017).
     */
    public function setTransactionIsolationSql(TransactionIsolationLevel $level): string;

    public function getBooleanLiteral(bool $value): string;

    public function getAdvisoryLockSql(int $key): string;

    public function getTryAdvisoryLockSql(int $key): string;

    /** The SQL that releases a session lock, or null when the lock is transaction-scoped. */
    public function getReleaseAdvisoryLockSql(int $key): ?string;

    public function getSetSchemaPathSql(string $schema): string;

    // ── Capability Detection ─────────────────────────────────────────────

    public function supportsSavepoints(): bool;

    public function supportsSchemas(): bool;

    public function supportsReturning(): bool;

    public function supportsAdvisoryLocks(): bool;

    public function supportsCommonTableExpressions(): bool;

    public function supportsJsonOperations(): bool;

    public function maxPlaceholders(): int;
}
