<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Platform;

use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Enum\TransactionIsolationLevel;
use KaririCode\Database\Exception\PlatformException;
use KaririCode\Database\ValueObject\PlatformVersion;

/**
 * The SQLite dialect: double-quote quoting and ON CONFLICT upserts, with
 * limits read from the library version: 999 bound parameters before 3.32
 * and 32766 after, savepoints from 3.6, RETURNING from 3.35, JSON from
 * 3.38. SQLite has no schemas and no advisory locks.
 *
 * Preconditions: only ReadUncommitted and Serializable map to SQLite
 * (PRAGMA read_uncommitted); the other levels, schemas and advisory locks
 * raise PlatformException (6080, 6082, 6083).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none; methods return SQL text.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Platform\SqlitePlatform;
 * use KaririCode\Database\ValueObject\PlatformVersion;
 *
 * $platform = new SqlitePlatform(new PlatformVersion('sqlite', 3, 45));
 *
 * assert($platform->maxPlaceholders() === 32766);
 * assert($platform->supportsReturning());
 * assert(!$platform->supportsAdvisoryLocks());
 * ```
 *
 * References: ADR-003; ADR-012 (placeholder limit for bulk inserts);
 * SPEC-001 §6.
 *
 * @see https://www.sqlite.org/limits.html#max_variable_number
 *
 * @api
 */
final class SqlitePlatform implements Platform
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
        return "datetime('now')";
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
            fn(string $c) => $this->quoteIdentifier($c) . ' = excluded.' . $this->quoteIdentifier($c),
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
        return match ($level) {
            TransactionIsolationLevel::ReadUncommitted => 'PRAGMA read_uncommitted = ON',
            TransactionIsolationLevel::Serializable => 'PRAGMA read_uncommitted = OFF',
            default => throw PlatformException::unsupportedFeature('isolation level ' . $level->toSql()),
        };
    }

    #[\Override]
    public function getBooleanLiteral(bool $value): string
    {
        return $value ? '1' : '0';
    }

    #[\Override]
    public function getAdvisoryLockSql(int $key): string
    {
        throw PlatformException::advisoryLocksNotSupported();
    }

    #[\Override]
    public function getTryAdvisoryLockSql(int $key): string
    {
        throw PlatformException::advisoryLocksNotSupported();
    }

    #[\Override]
    public function getSetSchemaPathSql(string $schema): string
    {
        throw PlatformException::schemasNotSupported();
    }

    #[\Override]
    public function supportsSavepoints(): bool
    {
        return $this->version->gte(3, 6);
    }

    #[\Override]
    public function supportsSchemas(): bool
    {
        return false;
    }

    #[\Override]
    public function supportsReturning(): bool
    {
        return $this->version->gte(3, 35);
    }

    #[\Override]
    public function supportsAdvisoryLocks(): bool
    {
        return false;
    }

    #[\Override]
    public function supportsCommonTableExpressions(): bool
    {
        return $this->version->gte(3, 8);
    }

    #[\Override]
    public function supportsJsonOperations(): bool
    {
        return $this->version->gte(3, 38);
    }

    #[\Override]
    public function maxPlaceholders(): int
    {
        // SQLITE_MAX_VARIABLE_NUMBER: 999 before 3.32.0; 32766 from it on.
        // Measured with SQLite 3.45.2: 32766 accepted, 32767 refused.
        return $this->version->gte(3, 32) ? 32766 : 999;
    }

    /** pg_advisory_xact_lock is released by the server at the end of the transaction; SQLite has no advisory locks. */
    #[\Override]
    public function getReleaseAdvisoryLockSql(int $key): ?string
    {
        return null;
    }
}
