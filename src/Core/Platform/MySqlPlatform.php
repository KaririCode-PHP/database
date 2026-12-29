<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Platform;

use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Enum\TransactionIsolationLevel;
use KaririCode\Database\Exception\ConfigurationException;
use KaririCode\Database\ValueObject\PlatformVersion;

/**
 * The MySQL and MariaDB dialect: backtick quoting, ON DUPLICATE KEY UPDATE
 * upserts, GET_LOCK advisory locks, session isolation and USE for the
 * tenant switch, with features chosen by version: RETURNING from MariaDB
 * 10.5, CTEs from MySQL 8.0 and MariaDB 10.2, JSON from MySQL 5.7 and
 * MariaDB 10.2.
 *
 * Preconditions: advisory-lock keys are integers used as lock names for
 * the whole server, across databases, so applications sharing a server
 * need separate key ranges. The locks belong to the session: release them
 * with releaseAdvisoryLock(), or they last until the session ends.
 * getSetSchemaPathSql() refuses a name with a character beyond U+FFFF,
 * such as an emoji (ConfigurationException 6013), since MySQL would take
 * it for another one.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none; methods return SQL text.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Platform\MySqlPlatform;
 * use KaririCode\Database\ValueObject\PlatformVersion;
 *
 * $platform = new MySqlPlatform(new PlatformVersion('mariadb', 10, 11));
 *
 * assert($platform->getUpsertSql('stock', ['sku', 'qty'], ['sku'])
 *     === 'INSERT INTO `stock` (`sku`, `qty`) VALUES (?, ?) '
 *     . 'ON DUPLICATE KEY UPDATE `qty` = VALUES(`qty`)');
 * assert($platform->supportsReturning());
 * ```
 *
 * References: ADR-003 (version-aware platforms); SPEC-001 §6.
 *
 * @see https://dev.mysql.com/doc/refman/8.4/en/locking-functions.html
 *
 * @api
 */
final class MySqlPlatform implements Platform
{
    private const int BLOCKING_LOCK_TIMEOUT_SECONDS = 31_536_000;

    public function __construct(
        public readonly PlatformVersion $version,
    ) {}


    // ── Identifier Quoting ───────────────────────────────────────────────

    #[\Override]
    public function quoteIdentifier(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    // ── SQL Generation ───────────────────────────────────────────────────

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
        return 'NOW()';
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
        $updates = array_map(
            fn(string $c) => $this->quoteIdentifier($c) . ' = VALUES(' . $this->quoteIdentifier($c) . ')',
            array_diff($columns, $conflictColumns),
        );

        // With no column outside the key, "col = col" is the empty update: the existing row stays.
        if ($updates === []) {
            $first = $this->quoteIdentifier((string) reset($conflictColumns));
            $updates = ["{$first} = {$first}"];
        }

        return sprintf(
            'INSERT INTO %s (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
            $this->quoteIdentifier($table),
            implode(', ', $quoted),
            implode(', ', $placeholders),
            implode(', ', $updates),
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
        // SESSION: without it the level holds for the next transaction only, and
        // transactionIsolation() would report a wrong level after it.
        return 'SET SESSION TRANSACTION ISOLATION LEVEL ' . $level->toSql();
    }

    #[\Override]
    public function getBooleanLiteral(bool $value): string
    {
        return $value ? '1' : '0';
    }

    #[\Override]
    public function getAdvisoryLockSql(int $key): string
    {
        // MariaDB returns NULL for a negative timeout (MySQL reads it as infinite):
        // one year works on both.
        return "SELECT GET_LOCK('{$key}', " . self::BLOCKING_LOCK_TIMEOUT_SECONDS . ')';
    }

    #[\Override]
    public function getTryAdvisoryLockSql(int $key): string
    {
        return "SELECT GET_LOCK('{$key}', 0)";
    }

    /**
     * MySQL advisory locks are session-scoped — they persist beyond
     * the transaction. Must be explicitly released.
     * Ref: MySQL docs §14.7.5.5 — GET_LOCK / RELEASE_LOCK
     */
    #[\Override]
    public function getReleaseAdvisoryLockSql(int $key): string
    {
        return "SELECT RELEASE_LOCK('{$key}')";
    }

    #[\Override]
    public function getSetSchemaPathSql(string $schema): string
    {
        return 'USE ' . $this->quoteIdentifier(self::wholeName($schema));
    }

    /**
     * The name of a database, unless MySQL takes it for another one without an error, as it does in a session in UTF-8
     * with a character beyond U+FFFF, such as an emoji, or a byte that is no UTF-8. MariaDB refuses both itself.
     *
     * @internal for TenancyMiddleware and PdoMySqlDriver, which know the charset; without it only the character is found
     *
     * @throws ConfigurationException 6013
     */
    public static function wholeName(string $name, ?string $charset = null): string
    {
        $isAnother = match (true) {
            $charset === null => preg_match('/[\x{10000}-\x{10FFFF}]/u', $name) === 1,
            str_starts_with(strtolower($charset), 'utf8') => preg_match('/\A[\x{0}-\x{FFFF}]*+\z/u', $name) !== 1,
            default => false,
        };

        return $isAnother ? throw ConfigurationException::databaseNotFound(new \DomainException('MySQL keeps only the characters of UTF-8 up to U+FFFF in a name.')) : $name;
    }

    // ── Capability Detection ─────────────────────────────────────────────

    #[\Override]
    public function supportsSavepoints(): bool
    {
        return true;
    }

    #[\Override]
    public function supportsSchemas(): bool
    {
        return false;
    }

    #[\Override]
    public function supportsReturning(): bool
    {
        return $this->version->isMariaDb() && $this->version->gte(10, 5);
    }

    #[\Override]
    public function supportsAdvisoryLocks(): bool
    {
        return true;
    }

    #[\Override]
    public function supportsCommonTableExpressions(): bool
    {
        if ($this->version->isMariaDb()) {
            return $this->version->gte(10, 2);
        }

        return $this->version->gte(8, 0);
    }

    #[\Override]
    public function supportsJsonOperations(): bool
    {
        if ($this->version->isMariaDb()) {
            return $this->version->gte(10, 2);
        }

        return $this->version->gte(5, 7);
    }

    #[\Override]
    public function maxPlaceholders(): int
    {
        return 65535;
    }
}
