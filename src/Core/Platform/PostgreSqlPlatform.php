<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Platform;

use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Enum\TransactionIsolationLevel;
use KaririCode\Database\ValueObject\PlatformVersion;

/**
 * The PostgreSQL dialect: double-quote quoting, ON CONFLICT upserts,
 * transaction-scoped advisory locks, session isolation through
 * default_transaction_isolation and SET search_path for schemas; supports
 * RETURNING, CTEs and, from 9.4, JSON operations.
 *
 * Preconditions: advisory locks are pg_advisory_xact_lock(): take them
 * inside a transaction; they are released at commit or rollback, so
 * releaseAdvisoryLock() has nothing to do. getSetSchemaPathSql() refuses a
 * name that the server would take for another one: more than 63 bytes in
 * UTF-8, or "$user" (ConfigurationException 6013).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none; methods return SQL text.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Platform\PostgreSqlPlatform;
 * use KaririCode\Database\ValueObject\PlatformVersion;
 *
 * $platform = new PostgreSqlPlatform(new PlatformVersion('postgresql', 16));
 *
 * assert($platform->getSetSchemaPathSql('tenant_42') === 'SET search_path TO "tenant_42", public');
 * assert($platform->getLimitSql('SELECT * FROM orders', 20, 40)
 *     === 'SELECT * FROM orders LIMIT 20 OFFSET 40');
 * ```
 *
 * References: ADR-003; ADR-019; SPEC-001 §3.3 and §6.
 *
 * @see https://www.postgresql.org/docs/current/explicit-locking.html#ADVISORY-LOCKS
 *
 * @api
 */
final class PostgreSqlPlatform implements Platform
{
    public function __construct(
        public readonly PlatformVersion $version,
    ) {}


    #[\Override]
    public function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    #[\Override]
    public function getLimitSql(string $query, ?int $limit, ?int $offset = null): string
    {
        if ($limit === null) {
            return $query;
        }

        $sql = $query . ' LIMIT ' . $limit;

        if ($offset !== null && $offset > 0) {
            $sql .= ' OFFSET ' . $offset;
        }

        return $sql;
    }

    #[\Override]
    public function currentTimestampSql(): string
    {
        return 'CURRENT_TIMESTAMP';
    }

    /**
     * @param list<string> $columns
     * @param list<string> $conflictColumns
     */
    #[\Override]
    public function getUpsertSql(string $table, array $columns, array $conflictColumns): string
    {
        $quoted = array_map(fn(string $c) => $this->quoteIdentifier($c), $columns);
        $placeholders = array_fill(0, count($columns), '?');
        $conflict = array_map(fn(string $c) => $this->quoteIdentifier($c), $conflictColumns);
        $updates = array_map(
            fn(string $c) => $this->quoteIdentifier($c) . ' = EXCLUDED.' . $this->quoteIdentifier($c),
            array_diff($columns, $conflictColumns),
        );

        // With no column outside the key there is nothing to update: the existing row stays.
        $action = $updates === [] ? 'DO NOTHING' : 'DO UPDATE SET ' . implode(', ', $updates);

        return sprintf(
            'INSERT INTO %s (%s) VALUES (%s) ON CONFLICT (%s) %s',
            $this->quoteIdentifier($table),
            implode(', ', $quoted),
            implode(', ', $placeholders),
            implode(', ', $conflict),
            $action,
        );
    }

    /**
     * @param list<string> $columns
     */
    #[\Override]
    public function getBulkInsertSql(string $table, array $columns, int $rowCount): string
    {
        $quoted = array_map(fn(string $c) => $this->quoteIdentifier($c), $columns);
        $rowPlaceholder = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $allRows = implode(', ', array_fill(0, $rowCount, $rowPlaceholder));

        return sprintf(
            'INSERT INTO %s (%s) VALUES %s',
            $this->quoteIdentifier($table),
            implode(', ', $quoted),
            $allRows,
        );
    }

    /**
     * @deprecated 5.1.0 Renamed transactionIsolationSql() in 6.0.0: a name that reads as a setter does not return a value (Specification 4.8.1 §18, E-089; ADR-017).
     */
    #[\Override]
    public function setTransactionIsolationSql(TransactionIsolationLevel $level): string
    {
        // PgSQL expects spaces, not underscores: 'read committed', not 'read_committed'
        $levelStr = strtolower($level->toSql());

        return "SET default_transaction_isolation TO '{$levelStr}'";
    }

    #[\Override]
    public function getBooleanLiteral(bool $value): string
    {
        return $value ? 'TRUE' : 'FALSE';
    }

    #[\Override]
    public function getAdvisoryLockSql(int $key): string
    {
        return "SELECT pg_advisory_xact_lock({$key})";
    }

    #[\Override]
    public function getTryAdvisoryLockSql(int $key): string
    {
        return "SELECT pg_try_advisory_xact_lock({$key})";
    }

    #[\Override]
    public function getSetSchemaPathSql(string $schema): string
    {
        return 'SET search_path TO ' . PostgreSqlName::searchPath($schema);
    }

    #[\Override]
    public function supportsSavepoints(): bool
    {
        return true;
    }

    #[\Override]
    public function supportsSchemas(): bool
    {
        return true;
    }

    #[\Override]
    public function supportsReturning(): bool
    {
        return true;
    }

    #[\Override]
    public function supportsAdvisoryLocks(): bool
    {
        return true;
    }

    #[\Override]
    public function supportsCommonTableExpressions(): bool
    {
        return true;
    }

    #[\Override]
    public function supportsJsonOperations(): bool
    {
        return $this->version->gte(9, 4);
    }

    #[\Override]
    public function maxPlaceholders(): int
    {
        // The limit of libpq: PQ_QUERY_PARAM_MAX_LIMIT = 65535 (libpq-fe.h).
        return 65535;
    }

    /** pg_advisory_xact_lock is released by the server at the end of the transaction; SQLite has no advisory locks. */
    #[\Override]
    public function getReleaseAdvisoryLockSql(int $key): ?string
    {
        return null;
    }
}
