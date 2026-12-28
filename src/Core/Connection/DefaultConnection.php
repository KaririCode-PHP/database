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
use KaririCode\Database\Exception\ConnectionException;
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
 * transaction. What happens when the server ends a transaction is in the
 * docblock of the contract.
 *
 * Thread-safety: one session with a nesting counter; not safe to share
 * between concurrent requests.
 *
 * Side effects: talks to the server; dispatches QueryExecuted,
 * ConnectionError and the transaction events, whose payloads include the
 * bound values; executeCacheQuery() reads and writes the cache. A failed
 * statement is rethrown after its ConnectionError event. Inside a
 * transaction one more statement asks whether the server still has it:
 * SELECT 1 on PostgreSQL, before a commit that follows an error; DO 0 on
 * MySQL and MariaDB, after an error and before what follows a CALL or an
 * unbuffered result. ROW_COUNT() and FOUND_ROWS() then describe DO 0.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\DefaultConnection;
 * use KaririCode\Database\Core\Driver\PdoSqliteDriver;
 * use KaririCode\Database\Core\Platform\SqlitePlatform;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 * use KaririCode\Database\ValueObject\PlatformVersion;
 *
 * $session = (new PdoSqliteDriver())->connect(new ConnectionParams(driver: 'pdo_sqlite'));
 * $sqlite = new SqlitePlatform(new PlatformVersion('sqlite', 3, 45));
 * $connection = new DefaultConnection($session, $sqlite);
 * $connection->executeStatement('CREATE TABLE accounts (id INTEGER, cents INTEGER)');
 * $connection->insert('accounts', ['id' => 7, 'cents' => 5000]);
 *
 * $balance = $connection->transactional(static function () use ($connection): mixed {
 *     $connection->executeStatement('UPDATE accounts SET cents = cents - ? WHERE id = ?', [1000, 7]);
 *
 *     return $connection->executeQuery('SELECT cents FROM accounts WHERE id = ?', [7])->fetchOne();
 * });
 *
 * assert($balance === 4000);
 * ```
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

    private readonly TransactionBoundaries $boundaries;
    private readonly ServerTransaction $serverTransaction;
    private TransactionIsolationLevel $isolationLevel = TransactionIsolationLevel::ReadCommitted;

    /** What tells the rows of this connection from another's in a shared result cache. */
    private string $cacheScope = '';

    public function __construct(
        private readonly DriverConnection $driverConnection,
        public readonly Platform $platform,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ?CacheInterface $defaultCache = null,
    ) {
        $this->boundaries = new TransactionBoundaries();
        $this->serverTransaction = new ServerTransaction($driverConnection, $platform);
    }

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
            $this->requireTransaction();
            $result = $this->query(sql: $sql, params: $params, types: $types);
            $this->emit(new QueryExecuted(sql: $sql, params: $params, types: $types, executionTimeMs: (hrtime(true) - $start) / 1_000_000, rowCount: $result->rowCount()));

            return $result;
        } catch (\Throwable $e) {
            $this->reportFailure(new ConnectionError(exception: $e, sql: $sql, params: $params));

            throw $e;
        }
    }

    /**
     * While a transaction is open an entry is read, but none is stored: what
     * this session sees may be undone, or older than what another one has
     * committed since the transaction began.
     *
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

        $cacheKey = $this->resultCacheKey(sql: $sql, params: $params, types: $types, cacheProfile: $cacheProfile);

        // PSR-16: the sentinel tells "absent" from a stored empty array.
        $rows = $this->cachedRows($cache->get($cacheKey, self::CACHE_MISS));

        if ($rows !== null) {
            return new CachedResult($rows);
        }

        $inTransaction = $this->boundaries->level > 0 || $this->serverTransaction->isOpenOnTheHandle();
        $rows = $this->executeQuery(sql: $sql, params: $params, types: $types)->fetchAllAssociative();

        if (!$inTransaction) {
            $cache->set(key: $cacheKey, value: $rows, ttl: $cacheProfile->ttl > 0 ? $cacheProfile->ttl : null);
        }

        return new CachedResult($rows);
    }

    /**
     * The key under which executeCacheQuery() stores the result of the same
     * four arguments on this connection. Delete it from the store after the
     * commit of a write that changes those rows:
     *
     *     $sql = 'SELECT price FROM products WHERE id = ?';
     *     $connection->update('products', ['price' => 20], ['id' => 7]);
     *     $cache->delete($connection->resultCacheKey($sql, [7], [], $profile));
     *
     * The key holds the server, database, user and tenant that the
     * connection was opened for, so a connection opened with the same
     * parameters gives the same key, and a replica of a ReadWriteConnection
     * another one. A key of the profile comes back as it is.
     *
     * @param array<int|string, int> $types
     * @param array<int|string, mixed> $params
     *
     * @since 5.2.0
     */
    public function resultCacheKey(
        string $sql,
        array $params,
        array $types,
        CacheProfile $cacheProfile,
    ): string {
        return $cacheProfile->generateCacheKey(sql: $sql, params: $params, types: $types, scope: $this->cacheScope);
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
            $this->requireTransaction();
            $affected = empty($params) ? $this->exec($sql) : $this->query(sql: $sql, params: $params, types: $types)->rowCount();
            $duration = (hrtime(true) - $start) / 1_000_000;
            $this->emit(new QueryExecuted(sql: $sql, params: $params, types: $types, executionTimeMs: $duration, rowCount: $affected));

            return $affected;
        } catch (\Throwable $e) {
            $this->reportFailure(new ConnectionError(exception: $e, sql: $sql, params: $params));

            throw $e;
        }
    }

    // ── Transactions ─────────────────────────────────────────────────────

    #[\Override]
    public function beginTransaction(): void
    {
        $this->boundaries->requireNoneUnfinished();
        $nextLevel = $this->boundaries->level + 1;

        // Verify savepoint support before mutating state (nested case only).
        if ($nextLevel > 1 && !$this->platform->supportsSavepoints()) {
            throw PlatformException::savepointsNotSupported();
        }

        if ($nextLevel === 1) {
            $this->driverConnection->beginTransaction();
        } else {
            $this->createSavepoint($this->getSavepointName($nextLevel));
            $this->boundaries->requireNoneUnfinished();
        }

        // Publish the new depth only after the driver has opened the boundary.
        $this->boundaries->open();
        $this->emit(new TransactionBegun($this->boundaries->level));
    }

    /**
     * Commits, or releases the savepoint of a nested transaction. A refused
     * commit that ended the transaction leaves the level at 0; the rollBack()
     * that usually follows it then has nothing to do and does not throw.
     */
    #[\Override]
    public function commit(): void
    {
        if ($this->boundaries->failureMayBeUnread) {
            $this->askAboutUnreadFailure();
        }

        $this->refuseCommitOfAnEndedTransaction();

        if ($this->boundaries->level === 1) {
            $this->commitOnTheServer();
        } else {
            $this->releaseSavepoint($this->getSavepointName($this->boundaries->level));
        }

        $this->boundaries->close();
        $this->emit(new TransactionCommitted($this->boundaries->level));
    }

    /**
     * Rolls back to the savepoint of a nested transaction, or the whole
     * transaction. When the server ended the transaction before, it only ends
     * the boundary of the caller, so the failure that did it is not replaced.
     */
    #[\Override]
    public function rollBack(): void
    {
        if ($this->boundaries->level === 0) {
            $this->finishEndedTransaction();

            return;
        }

        $toSavepoint = $this->boundaries->level > 1;

        if ($toSavepoint) {
            $this->rollBackToOwnSavepoint();
            $this->boundaries->close();
        } else {
            // Whatever ROLLBACK answers, nothing of the transaction is stored any more.
            $this->boundaries->close();
            $this->driverConnection->rollBack();
        }

        $this->emit(new TransactionRolledBack($this->boundaries->level, $toSavepoint));
    }

    /**
     * Commits every write of the callback, or none. The exception that
     * stopped it reaches the caller, and then the transaction of the caller is
     * as it was before the call; or, when the server ended it (a deadlock on
     * MySQL, a lost session), nothing of it is stored, the level is 0 and
     * every statement is TransactionException 6060 until the outermost
     * transactional() has ended.
     *
     * @throws \Throwable what the callback threw; TransactionException 6060 when the transaction was over before the end
     *                    of the callback, and 6062 when the callback hid an error after which PostgreSQL commits nothing
     */
    #[\Override]
    public function transactional(callable $callback): mixed
    {
        $entryDepth = $this->boundaries->depth();
        $around = $this->boundaries->enterTransactional();

        try {
            $this->beginTransaction();

            return $this->commitDownTo($entryDepth, $this->runCallback($callback));
        } catch (\Throwable $e) {
            // A listener may throw after a successful commit or savepoint
            // release. Never roll back the caller's transaction in that case.
            $this->rollBackDownTo($entryDepth);

            throw $e;
        } finally {
            $this->boundaries->leave($around);
        }
    }

    #[\Override]
    public function isTransactionActive(): bool
    {
        return $this->boundaries->level > 0;
    }

    #[\Override]
    public function transactionNestingLevel(): int
    {
        return $this->boundaries->level;
    }

    /** @internal for ReadWriteConnection: a caller still has to end a transaction that is over, so no statement runs */
    public function refusesStatements(): bool
    {
        return $this->boundaries->refusesStatements();
    }

    // ── Savepoints ───────────────────────────────────────────────────────

    #[\Override]
    public function createSavepoint(string $name): void
    {
        $this->requireTransaction();
        $this->exec('SAVEPOINT ' . $name);
    }

    #[\Override]
    public function releaseSavepoint(string $name): void
    {
        $this->requireTransaction();
        $this->exec('RELEASE SAVEPOINT ' . $name);
    }

    #[\Override]
    public function rollBackSavepoint(string $name): void
    {
        $this->requireTransaction();
        $this->exec('ROLLBACK TO SAVEPOINT ' . $name);
    }

    // ── Isolation Level ──────────────────────────────────────────────────

    #[\Override]
    public function setTransactionIsolation(TransactionIsolationLevel $level): void
    {
        // The contract gets the replacement in 6.0.0: a method added to it in 5.x would
        // break every platform that implements it outside this package (ADR-017).
        /** @psalm-suppress DeprecatedMethod */
        $sql = $this->platform->setTransactionIsolationSql($level);
        $this->exec($sql);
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

        $this->requireTransaction();

        // SELECT-based: must use prepare+execute to consume result set
        $result = $this->query($this->platform->getAdvisoryLockSql($key));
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

        $this->requireTransaction();
        $result = $this->query($this->platform->getTryAdvisoryLockSql($key));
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

        // Runs after the end of a transaction too: the lock of the session outlives it.
        $result = $this->query($sql);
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
        try {
            return $this->driverConnection->lastInsertId($name);
        } catch (\Throwable $e) {
            // On PostgreSQL this is a query of its own, and its failure one of the transaction.
            $this->noteStatement($e);

            throw $e;
        }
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
        } catch (\Throwable $e) {
            $this->noteStatement($e);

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

    /** For a failure that is on its way to the caller: that of a listener does not take its place. */
    private function reportFailure(object $event): void
    {
        try {
            $this->emit($event);
        } catch (\Throwable) {
            // The caller gets the first failure.
        }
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

    /** @throws TransactionException 6060 when a caller believes in a transaction that is over */
    private function requireTransaction(): void
    {
        if ($this->boundaries->failureMayBeUnread) {
            $this->askAboutUnreadFailure();
        }

        if ($this->boundaries->refusesStatements()) {
            throw TransactionException::noActiveTransaction($this->boundaries->cause);
        }
    }

    /** Nobody has seen a failure that PDO dropped, so the server says whether the transaction is still open before anything follows. */
    private function askAboutUnreadFailure(): void
    {
        try {
            $this->exec(ServerTransaction::QUESTION);
        } catch (\Throwable) {
            // Noted. Without an answer what follows fails too: the session is lost, or the rows are still being read.
        }
    }

    /** Learns from each statement of a transaction whether the server still has it. */
    private function noteStatement(?\Throwable $failure = null): void
    {
        if ($this->boundaries->level === 0) {
            return;
        }

        $this->boundaries->record($failure);

        if ($this->serverTransaction->isOver($failure)) {
            $this->boundaries->end(unfinished: $this->boundaries->level, cause: $failure, rolledBack: $this->serverTransaction->clear($failure));
        }
    }

    /**
     * @param array<int|string, int> $types
     * @param array<int|string, mixed> $params
     */
    private function query(string $sql, array $params = [], array $types = []): Result
    {
        try {
            $stmt = $this->driverConnection->prepare($sql);
            $this->bindParameters(stmt: $stmt, params: $params, types: $types);
            $result = $stmt->execute();
        } catch (\Throwable $e) {
            $this->noteStatement($e);

            throw $e;
        }

        if ($this->boundaries->level === 0) {
            return $result;
        }

        $this->noteStatement();

        return $this->boundaries->level > 0 ? $this->observed($sql, $result) : $result;
    }

    /** The server may send a failure with the rows, when it has already answered the statement. */
    private function observed(string $sql, Result $result): ObservedResult
    {
        if ($this->serverTransaction->mayFailUnread($sql, $result)) {
            $this->boundaries->expectUnreadFailure();
        }

        return new ObservedResult($result, $this->noteStatement(...));
    }

    private function exec(string $sql): int
    {
        try {
            $affected = $this->driverConnection->exec($sql);
        } catch (\Throwable $e) {
            $this->noteStatement($e);

            throw $e;
        }

        $this->noteStatement();

        return $affected;
    }

    /** Nothing is left to commit. For the outermost boundary this was the end, and the usual rollBack() may follow. */
    private function refuseCommitOfAnEndedTransaction(): void
    {
        if ($this->boundaries->level > 0) {
            return;
        }

        $refused = TransactionException::noActiveTransaction($this->boundaries->cause);

        if ($this->boundaries->unfinished === 1) {
            $this->finishRefusedCommit();
        }

        throw $refused;
    }

    private function commitOnTheServer(): void
    {
        $failure = $this->boundaries->failure;

        if ($failure !== null && $this->boundaries->ranStatement && $this->serverTransaction->refusesToCommit()) {
            $this->serverTransaction->rollBack();
            $this->endRefusedCommit($failure, rolledBack: true);

            throw TransactionException::commitFailed($failure);
        }

        try {
            $this->driverConnection->commit();
        } catch (\Throwable $e) {
            if ($this->serverTransaction->isOver($e)) {
                // A session lost during COMMIT may have committed.
                $this->endRefusedCommit($e, rolledBack: !$e instanceof ConnectionException && $this->serverTransaction->clear($e));
            }

            throw $e;
        }
    }

    private function endRefusedCommit(\Throwable $cause, bool $rolledBack): void
    {
        $this->boundaries->end(unfinished: 1, cause: $cause, rolledBack: $rolledBack);
        $this->finishRefusedCommit();
    }

    private function finishRefusedCommit(): void
    {
        if ($this->boundaries->finish()) {
            $this->reportFailure(new TransactionRolledBack(0, false));
        }

        $this->boundaries->refuseCommit();
    }

    /** The server ended the transaction, or refused its commit: the caller only says that it is done. */
    private function finishEndedTransaction(): void
    {
        if ($this->boundaries->unfinished === 0 && !$this->boundaries->forgetRefusedCommit()) {
            throw TransactionException::noActiveTransaction();
        }

        if ($this->boundaries->finish()) {
            $this->emit(new TransactionRolledBack(0, false));
        }
    }

    /** Without the savepoint there is no way back to the caller's writes alone: all of them go. */
    private function rollBackToOwnSavepoint(): void
    {
        $outerLevel = $this->boundaries->level - 1;

        try {
            $this->rollBackSavepoint($this->getSavepointName($this->boundaries->level));
        } catch (\Throwable $e) {
            $this->boundaries->end(unfinished: $outerLevel, cause: $e, rolledBack: $this->serverTransaction->clear($e));

            throw $e;
        }
    }

    private function runCallback(callable $callback): mixed
    {
        $around = $this->boundaries->enterCallback();

        try {
            return $callback($this);
        } finally {
            $this->boundaries->leave($around);
        }
    }

    /**
     * Commits what the callback left open too, and never a boundary of the caller.
     *
     * @return mixed $result, once it is stored
     */
    private function commitDownTo(int $depth, mixed $result): mixed
    {
        if ($this->boundaries->depth() <= $depth) {
            throw TransactionException::noActiveTransaction();
        }

        while ($this->boundaries->depth() > $depth) {
            $this->commit();
        }

        return $result;
    }

    /** Each rollBack() ends one boundary, whether it throws or not. */
    private function rollBackDownTo(int $depth): void
    {
        while ($this->boundaries->depth() > $depth) {
            try {
                $this->rollBack();
            } catch (\Throwable) {
                // The caller gets the failure that led here, which says more.
            }
        }

        if ($depth === 0) {
            $this->boundaries->forgetRefusedCommit();
        }
    }

    /** GET_LOCK returns 1, 0 (timeout) or NULL (error); pg_advisory_xact_lock returns void. */
    private static function blockingLockAcquired(mixed $value): bool
    {
        return $value !== null && $value !== false && $value !== 0 && $value !== '0';
    }
}
