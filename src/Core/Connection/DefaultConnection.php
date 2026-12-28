<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Connection;

use KaririCode\Database\Core\Cache\CachedResult;
use KaririCode\Database\Core\Cache\CacheProfile;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Contract\QueryBuilder;
use KaririCode\Database\Contract\Result;
use KaririCode\Database\Enum\ParameterType;
use KaririCode\Database\Enum\TransactionIsolationLevel;
use KaririCode\Database\Event\ConnectionError;
use KaririCode\Database\Event\QueryExecuted;
use KaririCode\Database\Event\TransactionBegun;
use KaririCode\Database\Event\TransactionCommitted;
use KaririCode\Database\Event\TransactionRolledBack;
use KaririCode\Database\Exception\PlatformException;
use KaririCode\Database\Exception\TransactionException;
use KaririCode\Database\Core\Query\SqlQueryBuilder;
use KaririCode\Database\Core\Type\ScalarValue;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * The connection applications use: runs queries and statements over a
 * driver session, nests transactions through savepoints, sets the session
 * isolation, takes advisory locks, caches query results through PSR-16 and
 * reports what it does as PSR-14 events.
 *
 * Preconditions: SQL and identifiers come from code; values are bound.
 * insert(), update() and delete() write table and column names unquoted.
 * A nested beginTransaction() needs a platform with savepoints
 * (PlatformException 6081). advisoryLock() blocks until the lock is free;
 * on PostgreSQL the locks are transaction-scoped, so take them inside a
 * transaction.
 *
 * Thread-safety: one session with a nesting counter; not safe to share
 * between concurrent requests.
 *
 * Side effects: talks to the server; dispatches QueryExecuted,
 * ConnectionError and the transaction events, whose payloads include the
 * bound values; executeCacheQuery() reads and writes the cache. A failed
 * statement is rethrown after its ConnectionError event.
 *
 * Example:
 *
 *     $total = $connection->transactional(static function (DefaultConnection $c): mixed {
 *         $c->executeStatement('UPDATE accounts SET balance = balance - ? WHERE id = ?', ['10.00', 7]);
 *         return $c->executeQuery('SELECT balance FROM accounts WHERE id = ?', [7])->fetchOne();
 *     });
 *
 * References: ADR-001; ADR-005 (savepoints, BUG-006); ADR-010 (result
 * cache); ADR-013 (events); SPEC-001 §4.
 *
 * @see https://www.postgresql.org/docs/current/explicit-locking.html#ADVISORY-LOCKS
 *
 * @api
 */
final class DefaultConnection implements Connection
{
    private const string CACHE_MISS = "\0kariricode.database.cache-miss";

    private int $transactionNestingLevel = 0;
    private TransactionIsolationLevel $isolationLevel = TransactionIsolationLevel::ReadCommitted;

    /** What tells the rows of this connection from another's in a shared result cache. */
    private string $cacheScope = '';

    public function __construct(
        private readonly DriverConnection $driverConnection,
        public readonly Platform $platform,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ?CacheInterface $defaultCache = null,
    ) {}

    /** @internal for ConnectionFactory, which knows what the session was opened for */
    public static function scoped(DriverConnection $driverConnection, Platform $platform, ?EventDispatcherInterface $eventDispatcher, string $cacheScope): self
    {
        $connection = new self(driverConnection: $driverConnection, platform: $platform, eventDispatcher: $eventDispatcher);
        $connection->cacheScope = $cacheScope;

        return $connection;
    }

    // ── Query Execution ──────────────────────────────────────────────────

    /**
     * @param array<int|string, int> $types
     * @param array<int|string, mixed> $params
     */
    #[\Override]
    public function executeQuery(
        string $sql,
        array $params = [],
        array $types = [],
    ): Result {
        $start = hrtime(true);

        try {
            $stmt = $this->driverConnection->prepare($sql);
            $this->bindParameters(stmt: $stmt, params: $params, types: $types);
            $result = $stmt->execute();

            $this->emit(new QueryExecuted(sql: $sql, params: $params, types: $types, executionTimeMs: (hrtime(true) - $start) / 1_000_000, rowCount: $result->rowCount()));

            return $result;
        } catch (\Throwable $e) {
            $this->emit(new ConnectionError(exception: $e, sql: $sql, params: $params));

            throw $e;
        }
    }

    /**
     * @param array<int|string, int> $types
     * @param array<int|string, mixed> $params
     */
    #[\Override]
    public function executeCacheQuery(
        string $sql,
        array $params,
        array $types,
        CacheProfile $cacheProfile,
    ): Result {
        $cache = $cacheProfile->cache ?? $this->defaultCache;

        if ($cache === null) {
            return $this->executeQuery(sql: $sql, params: $params, types: $types);
        }

        $cacheKey = $cacheProfile->generateCacheKey(sql: $sql, params: $params, types: $types, scope: $this->cacheScope);

        // PSR-16: the sentinel tells "absent" from a stored empty array.
        $rows = $this->cachedRows($cache->get($cacheKey, self::CACHE_MISS));

        if ($rows !== null) {
            return new CachedResult($rows);
        }

        $rows = $this->executeQuery(sql: $sql, params: $params, types: $types)->fetchAllAssociative();
        $cache->set(key: $cacheKey, value: $rows, ttl: $cacheProfile->ttl > 0 ? $cacheProfile->ttl : null);

        return new CachedResult($rows);
    }

    /**
     * @param array<int|string, int> $types
     * @param array<int|string, mixed> $params
     */
    #[\Override]
    public function executeStatement(
        string $sql,
        array $params = [],
        array $types = [],
    ): int {
        $start = hrtime(true);

        try {
            if (empty($params)) {
                $affected = $this->driverConnection->exec($sql);
            } else {
                $stmt = $this->driverConnection->prepare($sql);
                $this->bindParameters(stmt: $stmt, params: $params, types: $types);
                $result = $stmt->execute();
                $affected = $result->rowCount();
            }

            $duration = (hrtime(true) - $start) / 1_000_000;
            $this->emit(new QueryExecuted(sql: $sql, params: $params, types: $types, executionTimeMs: $duration, rowCount: $affected));

            return $affected;
        } catch (\Throwable $e) {
            $this->emit(new ConnectionError(exception: $e, sql: $sql, params: $params));

            throw $e;
        }
    }

    // ── Transactions ─────────────────────────────────────────────────────

    #[\Override]
    public function beginTransaction(): void
    {
        // Verify savepoint support before mutating state (nested case only).
        if ($this->transactionNestingLevel > 0 && !$this->platform->supportsSavepoints()) {
            throw PlatformException::savepointsNotSupported();
        }

        $nextLevel = $this->transactionNestingLevel + 1;

        if ($nextLevel === 1) {
            $this->driverConnection->beginTransaction();
        } else {
            $this->createSavepoint($this->getSavepointName($nextLevel));
        }

        // Publish the new depth only after the driver has opened the boundary.
        $this->transactionNestingLevel = $nextLevel;
        $this->emit(new TransactionBegun($this->transactionNestingLevel));
    }

    #[\Override]
    public function commit(): void
    {
        if ($this->transactionNestingLevel === 0) {
            throw TransactionException::noActiveTransaction();
        }

        if ($this->transactionNestingLevel === 1) {
            $this->driverConnection->commit();
        } else {
            $this->releaseSavepoint($this->getSavepointName($this->transactionNestingLevel));
        }

        --$this->transactionNestingLevel;
        $this->emit(new TransactionCommitted($this->transactionNestingLevel));
    }

    #[\Override]
    public function rollBack(): void
    {
        if ($this->transactionNestingLevel === 0) {
            throw TransactionException::noActiveTransaction();
        }

        if ($this->transactionNestingLevel === 1) {
            $this->driverConnection->rollBack();
            $toSavepoint = false;
        } else {
            $this->rollBackSavepoint($this->getSavepointName($this->transactionNestingLevel));
            $toSavepoint = true;
        }

        --$this->transactionNestingLevel;
        $this->emit(new TransactionRolledBack($this->transactionNestingLevel, $toSavepoint));
    }

    #[\Override]
    public function transactional(callable $callback): mixed
    {
        $entryLevel = $this->transactionNestingLevel;

        try {
            $this->beginTransaction();

            return $this->commitAfter($callback($this));
        } catch (\Throwable $e) {
            // A listener may throw after a successful commit or savepoint
            // release. Never roll back the caller's transaction in that case.
            if ($this->transactionNestingLevel > $entryLevel) {
                $this->rollBack();
            }

            throw $e;
        }
    }

    #[\Override]
    public function isTransactionActive(): bool
    {
        return $this->transactionNestingLevel > 0;
    }

    #[\Override]
    public function transactionNestingLevel(): int
    {
        return $this->transactionNestingLevel;
    }

    // ── Savepoints ───────────────────────────────────────────────────────

    #[\Override]
    public function createSavepoint(string $name): void
    {
        $this->driverConnection->exec('SAVEPOINT ' . $name);
    }

    #[\Override]
    public function releaseSavepoint(string $name): void
    {
        $this->driverConnection->exec('RELEASE SAVEPOINT ' . $name);
    }

    #[\Override]
    public function rollBackSavepoint(string $name): void
    {
        $this->driverConnection->exec('ROLLBACK TO SAVEPOINT ' . $name);
    }

    // ── Isolation Level ──────────────────────────────────────────────────

    #[\Override]
    public function setTransactionIsolation(TransactionIsolationLevel $level): void
    {
        // The contract gets the replacement in 6.0.0: a method added to it in 5.x would
        // break every platform that implements it outside this package (ADR-017).
        /** @psalm-suppress DeprecatedMethod */
        $sql = $this->platform->setTransactionIsolationSql($level);
        $this->driverConnection->exec($sql);
        $this->isolationLevel = $level;
    }

    #[\Override]
    public function transactionIsolation(): TransactionIsolationLevel
    {
        return $this->isolationLevel;
    }

    // ── Advisory Locks ───────────────────────────────────────────────────

    #[\Override]
    public function advisoryLock(int $key): void
    {
        if (!$this->platform->supportsAdvisoryLocks()) {
            throw PlatformException::advisoryLocksNotSupported();
        }

        // SELECT-based: must use prepare+execute to consume result set
        $sql = $this->platform->getAdvisoryLockSql($key);
        $stmt = $this->driverConnection->prepare($sql);
        $result = $stmt->execute();
        $acquired = self::blockingLockAcquired($result->fetchOne());
        $result->free();

        if (!$acquired) {
            throw TransactionException::advisoryLockNotAcquired();
        }
    }

    #[\Override]
    public function tryAdvisoryLock(int $key): bool
    {
        if (!$this->platform->supportsAdvisoryLocks()) {
            throw PlatformException::advisoryLocksNotSupported();
        }

        $sql = $this->platform->getTryAdvisoryLockSql($key);
        $stmt = $this->driverConnection->prepare($sql);
        $result = $stmt->execute();
        // PostgreSQL's 't'/'f' as text: (bool) 'f' would be true.
        $acquired = ScalarValue::asBool($result->fetchOne() ?? false, 'boolean');
        $result->free();

        return $acquired;
    }

    /**
     * Releases a session-scoped advisory lock (MySQL only).
     * PostgreSQL advisory locks are transaction-scoped and auto-release
     * on commit/rollback — calling this on PgSQL is a no-op.
     */
    #[\Override]
    public function releaseAdvisoryLock(int $key): bool
    {
        if (!$this->platform->supportsAdvisoryLocks()) {
            return false;
        }

        $sql = $this->platform->getReleaseAdvisoryLockSql($key);

        // A transaction-scoped lock (PostgreSQL): the server releases it at the end of the transaction.
        if ($sql === null) {
            return true;
        }
        $stmt = $this->driverConnection->prepare($sql);
        $result = $stmt->execute();
        // PostgreSQL's 't'/'f' as text: (bool) 'f' would be true.
        $acquired = ScalarValue::asBool($result->fetchOne() ?? false, 'boolean');
        $result->free();

        return $acquired;
    }

    // ── Platform & Configuration ─────────────────────────────────────────


    #[\Override]
    public function nativeConnection(): object
    {
        return $this->driverConnection->nativeConnection();
    }

    // ── Query Builder Factory ────────────────────────────────────────────

    #[\Override]
    public function createQueryBuilder(): QueryBuilder
    {
        return new SqlQueryBuilder($this);
    }

    // ── Utilities ────────────────────────────────────────────────────────

    #[\Override]
    public function lastInsertId(?string $name = null): string
    {
        return $this->driverConnection->lastInsertId($name);
    }

    #[\Override]
    public function ping(): bool
    {
        try {
            // prepare/execute and free(): exec() with a SELECT leaves the result pending
            // on MySQL, and the next query fails with error 2014.
            $result = $this->driverConnection->prepare('SELECT 1')->execute();
            $result->free();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    // ── Convenience DML ──────────────────────────────────────────────────

    /**
     * @param array<int|string, int> $types
     * @param array<string, mixed> $data
     */
    #[\Override]
    public function insert(string $table, array $data, array $types = []): int
    {
        $columns = array_keys($data);
        $placeholders = array_fill(0, count($columns), '?');

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', $columns),
            implode(', ', $placeholders),
        );

        return $this->executeStatement(sql: $sql, params: array_values($data), types: $types);
    }

    /**
     * @param array<int|string, int> $types
     * @param array<string, mixed> $criteria
     * @param array<string, mixed> $data
     */
    #[\Override]
    public function update(string $table, array $data, array $criteria, array $types = []): int
    {
        $sets = array_map(fn(string $col) => "{$col} = ?", array_keys($data));
        $wheres = array_map(fn(string $col) => "{$col} = ?", array_keys($criteria));

        $sql = sprintf(
            'UPDATE %s SET %s WHERE %s',
            $table,
            implode(', ', $sets),
            implode(' AND ', $wheres),
        );

        return $this->executeStatement(
            sql: $sql,
            params: array_merge(array_values($data), array_values($criteria)),
            types: $types,
        );
    }

    /**
     * @param array<int|string, int> $types
     * @param array<string, mixed> $criteria
     */
    #[\Override]
    public function delete(string $table, array $criteria, array $types = []): int
    {
        $wheres = array_map(fn(string $col) => "{$col} = ?", array_keys($criteria));

        $sql = sprintf(
            'DELETE FROM %s WHERE %s',
            $table,
            implode(' AND ', $wheres),
        );

        return $this->executeStatement(sql: $sql, params: array_values($criteria), types: $types);
    }

    // ── Private Helpers ──────────────────────────────────────────────────

    /**
     * @param array<int|string, int> $types
     * @param array<int|string, mixed> $params
     */
    private function bindParameters(
        \KaririCode\Database\Contract\Statement $stmt,
        array $params,
        array $types,
    ): void {
        foreach (array_keys($params) as $key) {
            $stmt->bindValue(param: is_int($key) ? $key + 1 : $key, value: $params[$key], type: $types[$key] ?? ParameterType::STRING->value);
        }
    }

    private function getSavepointName(int $level): string
    {
        return 'kariricode_sp_' . $level;
    }


    private function emit(object $event): void
    {
        $this->eventDispatcher?->dispatch($event);
    }

    /** @return list<array<string, mixed>>|null an entry tampered with or of another shape counts as absent */
    private function cachedRows(mixed $cached): ?array
    {
        if (!is_array($cached) || !array_is_list($cached) || array_filter($cached, static fn(mixed $row): bool => !is_array($row)) !== []) {
            return null;
        }

        // The checks above make every row an array; the analysers do not narrow the
        // elements of a list through array_filter() (tool limitation, E-077).
        /** @var list<array<string, mixed>> $cached */
        return $cached;
    }

    private function commitAfter(mixed $result): mixed
    {
        $this->commit();

        return $result;
    }

    /** GET_LOCK returns 1, 0 (timeout) or NULL (error); pg_advisory_xact_lock returns void. */
    private static function blockingLockAcquired(mixed $value): bool
    {
        return $value !== null && $value !== false && $value !== 0 && $value !== '0';
    }
}
