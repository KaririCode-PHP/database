<?php

declare(strict_types=1);

namespace KaririCode\Database\Contract;

use KaririCode\Database\Core\Cache\CacheProfile;
use KaririCode\Database\Enum\TransactionIsolationLevel;

/**
 * The connection the ORM, DataFlow and Tenancy program against: queries
 * and statements with bound parameters, nested transactions through
 * savepoints, session isolation, advisory locks, result caching, a query
 * builder and convenience DML.
 *
 * Preconditions: SQL text and identifiers come from code. Values are
 * bound, but the table and column names given to insert(), update() and
 * delete() are written into the SQL unquoted. executeStatement() is for
 * statements without a result set: without parameters it runs through
 * exec(), and a SELECT there leaves its result pending on MySQL. On
 * PostgreSQL an advisory lock ends with the transaction: taken outside
 * one, it is gone when the call returns.
 *
 * Transactions: each beginTransaction() opens a boundary, and commit() or
 * rollBack() ends the innermost one; transactional() ends its own. After a
 * failure the transaction of the caller is intact, or nothing of it is
 * stored. The second happens when the server ends the transaction itself:
 * a deadlock, a refused commit, a lost session, or DDL on MySQL, which
 * commits what came before it. transactionNestingLevel() is then 0 and
 * isTransactionActive() false, and a statement, savepoint, lock, begin or
 * commit is refused (NoActiveTransactionException, with the failure as its
 * previous exception) until every open boundary is ended. The rollBack()
 * of a catch block ends one without an exception.
 *
 * Thread-safety: an implementation holds one session and is not safe to
 * share between concurrent requests.
 *
 * Side effects: every method except transactionNestingLevel(),
 * transactionIsolation() and createQueryBuilder() talks to the server.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Contract\Connection;
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())
 *     ->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
 * $connection->executeStatement('CREATE TABLE orders (customer_id INTEGER, total TEXT)');
 *
 * $place = static function (Connection $c, int $customerId, string $total): void {
 *     $c->transactional(static function () use ($c, $customerId, $total): void {
 *         $c->insert('orders', ['customer_id' => $customerId, 'total' => $total]);
 *     });
 * };
 * $place($connection, 7, '99.90');
 *
 * assert($connection->executeQuery('SELECT total FROM orders')->fetchOne() === '99.90');
 * ```
 *
 * References: ADR-001 (two layers); ADR-005 (savepoints); ADR-010 (result
 * cache); SPEC-001 §2.1 and §4.
 *
 * @see https://www.php.net/manual/en/book.pdo.php
 *
 * @api
 */
interface Connection
{
    // ── Query Execution ──────────────────────────────────────────────────

    /**
     * @param array<int|string, int> $types
     * @param array<int|string, mixed> $params
     */
    public function executeQuery(
        string $sql,
        array $params = [],
        array $types = [],
    ): Result;

    /**
     * The rows from the store of the profile or, when they are not there, from
     * the server. Those are stored, unless a transaction is open: they may be
     * undone. An entry is read in a transaction too, also when it changed those
     * rows: use executeQuery() after a write.
     *
     * @param array<int|string, int> $types
     * @param array<int|string, mixed> $params
     */
    public function executeCacheQuery(
        string $sql,
        array $params,
        array $types,
        CacheProfile $cacheProfile,
    ): Result;

    /**
     * @param array<int|string, int> $types
     * @param array<int|string, mixed> $params
     */
    public function executeStatement(
        string $sql,
        array $params = [],
        array $types = [],
    ): int;

    // ── Transactions ─────────────────────────────────────────────────────

    public function beginTransaction(): void;

    /**
     * A commit that the server refuses throws and ends the transaction; one
     * rollBack() after it, as in a catch block, does nothing. PostgreSQL
     * undoes a transaction in which a statement failed: its commit is refused
     * (6062) when an earlier statement would be lost with it. After a session
     * that was lost during the commit (6011) only the server knows whether the
     * transaction is stored.
     */
    public function commit(): void;

    public function rollBack(): void;

    /**
     * Commits what the callback wrote, or stores nothing of it and throws the
     * first failure: a deadlock is 6035, a refused foreign key 6033. A
     * callback that catches a failure which ended the transaction gets 6060
     * from its next statement, and so does the caller at the end.
     */
    public function transactional(callable $callback): mixed;

    /** False as soon as the server is known to have ended the transaction. */
    public function isTransactionActive(): bool;

    /** 0 without a transaction, also when the server ended it. */
    public function transactionNestingLevel(): int;

    // ── Savepoints ───────────────────────────────────────────────────────

    public function createSavepoint(string $name): void;

    public function releaseSavepoint(string $name): void;

    public function rollBackSavepoint(string $name): void;

    // ── Isolation Level ──────────────────────────────────────────────────

    /**
     * Sets the level of the transactions that this session begins afterwards.
     * Call it outside a transaction: on PostgreSQL a rollback undoes it, and
     * transactionIsolation() still returns the level that was asked for.
     */
    public function setTransactionIsolation(TransactionIsolationLevel $level): void;

    /** The level set through this connection, and read committed before that, whatever the server has. */
    public function transactionIsolation(): TransactionIsolationLevel;

    // ── Advisory Locks ───────────────────────────────────────────────────

    public function advisoryLock(int $key): void;

    public function tryAdvisoryLock(int $key): bool;

    /**
     * Releases a session-scoped advisory lock (MySQL).
     * On PostgreSQL, advisory locks are transaction-scoped and auto-release —
     * calling this is a no-op returning true.
     */
    public function releaseAdvisoryLock(int $key): bool;

    // ── Platform & Configuration ─────────────────────────────────────────

    public Platform $platform { get; }

    public function nativeConnection(): object;

    // ── Query Builder Factory ────────────────────────────────────────────

    public function createQueryBuilder(): QueryBuilder;

    // ── Utilities ────────────────────────────────────────────────────────

    /**
     * The id that the server gave the last inserted row. PostgreSQL is asked
     * for the last value of the sequence $name, or of the last one used, and
     * fails when this session has none: inside a transaction that failure
     * undoes it, as one of a statement does (commit()).
     */
    public function lastInsertId(?string $name = null): string;

    public function ping(): bool;

    // ── Convenience DML ──────────────────────────────────────────────────

    /**
     * @return int Affected rows
     * @param array<int|string, int> $types
     * @param array<string, mixed> $data
     */
    public function insert(string $table, array $data, array $types = []): int;

    /**
     * @return int Affected rows
     * @param array<int|string, int> $types
     * @param array<string, mixed> $criteria
     * @param array<string, mixed> $data
     */
    public function update(string $table, array $data, array $criteria, array $types = []): int;

    /**
     * @return int Affected rows
     * @param array<int|string, int> $types
     * @param array<string, mixed> $criteria
     */
    public function delete(string $table, array $criteria, array $types = []): int;
}
