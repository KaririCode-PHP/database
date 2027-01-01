<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Connection;

use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Contract\PrimaryConnection;
use KaririCode\Database\Contract\QueryBuilder;
use KaririCode\Database\Contract\Result;
use KaririCode\Database\Core\Cache\CacheProfile;
use KaririCode\Database\Enum\TransactionIsolationLevel;

/**
 * Routes reads to a replica and everything else to the primary, so read
 * traffic scales out while writes, transactions and locks stay on one
 * server. After the first write the connection is sticky by default:
 * later reads go to the primary too, so a request reads its own writes
 * despite replication lag.
 *
 * Preconditions: the replicas replicate the primary. With sticky false
 * reads leave the primary as soon as no transaction is open, so only use
 * it where stale reads right after a write are acceptable. No replica
 * answers before a transaction that the server ended is ended here too.
 * The query builder runs on the primary, and its executeStatement() counts
 * as a write too.
 *
 * Thread-safety: holds routing state for one request; not safe to share.
 *
 * Side effects: delegates to the connections it routes to; one replica is
 * picked at random on the first read and kept.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Contract\Connection;
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Core\Connection\ReadWriteConnection;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $open = static function (string $server): Connection {
 *     $c = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
 *     $c->executeStatement('CREATE TABLE nodes (name TEXT)');
 *     $c->insert('nodes', ['name' => $server]);
 *
 *     return $c;
 * };
 * $connection = new ReadWriteConnection($open('primary'), [$open('replica')]);
 * $read = static fn(): mixed => $connection->executeQuery('SELECT name FROM nodes')->fetchOne();
 *
 * assert($read() === 'replica');
 * $connection->update('nodes', ['name' => 'primary'], ['name' => 'primary']);
 * assert($read() === 'primary');   // sticky: after a write, reads stay on the primary
 * ```
 *
 * References: ADR-006 (read/write splitting); SPEC-001 §4.3.
 *
 * @see https://dev.mysql.com/doc/refman/8.4/en/replication-solutions-scaleout.html
 *
 * @api
 */
final class ReadWriteConnection implements PrimaryConnection
{
    public readonly Platform $platform;

    private bool $primaryOnly = false;
    private ?Connection $activeReplica = null;

    /**
     * @param Connection $write Primary connection
     * @param array<int, Connection> $reads Replica connections
     */
    public function __construct(
        private readonly Connection $write,
        private readonly array $reads,
        private readonly bool $sticky = true,
    ) {
        // The platform is the primary's and does not change: a fixed value, exposed as a property.
        $this->platform = $write->platform;
    }

    // ── Query Execution ──────────────────────────────────────────────────

    /**
     * @param array<int|string, int> $types
     * @param array<int|string, mixed> $params
     */
    #[\Override]
    public function executeQuery(string $sql, array $params = [], array $types = []): Result
    {
        return $this->getReadConnection()->executeQuery(sql: $sql, params: $params, types: $types);
    }

    /**
     * @param array<int|string, int> $types
     * @param array<int|string, mixed> $params
     */
    #[\Override]
    public function executeCacheQuery(string $sql, array $params, array $types, CacheProfile $cacheProfile): Result
    {
        return $this->getReadConnection()->executeCacheQuery(sql: $sql, params: $params, types: $types, cacheProfile: $cacheProfile);
    }

    /**
     * @param array<int|string, int> $types
     * @param array<int|string, mixed> $params
     */
    #[\Override]
    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        $this->markWrite();

        return $this->write->executeStatement(sql: $sql, params: $params, types: $types);
    }

    // ── Transactions (always primary) ────────────────────────────────────

    #[\Override]
    public function beginTransaction(): void
    {
        $this->markWrite();
        $this->write->beginTransaction();
    }

    #[\Override]
    public function commit(): void
    {
        $this->write->commit();
    }

    #[\Override]
    public function rollBack(): void
    {
        $this->write->rollBack();
    }

    #[\Override]
    public function transactional(callable $callback): mixed
    {
        $this->markWrite();

        return $this->write->transactional($callback);
    }

    #[\Override]
    public function isTransactionActive(): bool
    {
        return $this->write->isTransactionActive();
    }

    #[\Override]
    public function transactionNestingLevel(): int
    {
        return $this->write->transactionNestingLevel();
    }

    // ── Savepoints ───────────────────────────────────────────────────────

    #[\Override]
    public function createSavepoint(string $name): void
    {
        $this->write->createSavepoint($name);
    }
    #[\Override]
    public function releaseSavepoint(string $name): void
    {
        $this->write->releaseSavepoint($name);
    }
    #[\Override]
    public function rollBackSavepoint(string $name): void
    {
        $this->write->rollBackSavepoint($name);
    }

    // ── Isolation / Advisory ─────────────────────────────────────────────

    #[\Override]
    public function setTransactionIsolation(TransactionIsolationLevel $level): void
    {
        $this->write->setTransactionIsolation($level);
    }

    #[\Override]
    public function transactionIsolation(): TransactionIsolationLevel
    {
        return $this->write->transactionIsolation();
    }

    #[\Override]
    public function advisoryLock(int $key): void
    {
        $this->write->advisoryLock($key);
    }
    #[\Override]
    public function tryAdvisoryLock(int $key): bool
    {
        return $this->write->tryAdvisoryLock($key);
    }
    #[\Override]
    public function releaseAdvisoryLock(int $key): bool
    {
        return $this->write->releaseAdvisoryLock($key);
    }

    // ── Platform & Utilities ─────────────────────────────────────────────

    #[\Override]
    public function nativeConnection(): object
    {
        return $this->write->nativeConnection();
    }

    /**
     * The builder of a primary that is no PrimaryConnection runs its
     * statements itself, so a write through it is not seen here: call
     * ensureConnectedToPrimary() after it.
     */
    #[\Override]
    public function createQueryBuilder(): QueryBuilder
    {
        // Its statements pass through this connection, which sees the write; the primary is its only replica.
        return $this->createQueryBuilderFor(new self(write: $this, reads: [$this->write], sticky: false));
    }

    #[\Override]
    public function createQueryBuilderFor(Connection $connection): QueryBuilder
    {
        return $this->write instanceof PrimaryConnection ? $this->write->createQueryBuilderFor($connection) : $this->write->createQueryBuilder();
    }

    #[\Override]
    public function refusesStatements(): bool
    {
        return $this->write instanceof PrimaryConnection && $this->write->refusesStatements();
    }

    #[\Override]
    public function lastInsertId(?string $name = null): string
    {
        return $this->write->lastInsertId($name);
    }

    #[\Override]
    public function ping(): bool
    {
        return $this->write->ping();
    }

    // ── Convenience DML ──────────────────────────────────────────────────

    /**
     * @param array<int|string, int> $types
     * @param array<string, mixed> $data
     */
    #[\Override]
    public function insert(string $table, array $data, array $types = []): int
    {
        $this->markWrite();

        return $this->write->insert(table: $table, data: $data, types: $types);
    }

    /**
     * @param array<int|string, int> $types
     * @param array<string, mixed> $criteria
     * @param array<string, mixed> $data
     */
    #[\Override]
    public function update(string $table, array $data, array $criteria, array $types = []): int
    {
        $this->markWrite();

        return $this->write->update(table: $table, data: $data, criteria: $criteria, types: $types);
    }

    /**
     * @param array<int|string, int> $types
     * @param array<string, mixed> $criteria
     */
    #[\Override]
    public function delete(string $table, array $criteria, array $types = []): int
    {
        $this->markWrite();

        return $this->write->delete(table: $table, criteria: $criteria, types: $types);
    }

    // ── Explicit Routing ─────────────────────────────────────────────────

    public function ensureConnectedToPrimary(): void
    {
        $this->primaryOnly = true;
    }

    public function ensureConnectedToReplica(): void
    {
        if (!$this->primaryHasTransaction()) {
            $this->primaryOnly = false;
        }
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * Records that a write ran or a transaction opened.
     *
     * sticky=true (the default, ADR-006): the primary serves every read for
     * the rest of the request, so no read is stale through replication lag
     * (Doctrine DBAL 4.2 PrimaryReadReplicaConnection; Laravel 12.x, the
     * "sticky" option).
     *
     * sticky=false: only an open transaction keeps the reads on the primary;
     * outside one they go back to a replica. Use it only when the application
     * tolerates a stale read right after a write.
     */
    private function markWrite(): void
    {
        if ($this->sticky) {
            $this->primaryOnly = true;
        }
    }

    /** Active, or ended by the server before its callers are done: the primary refuses the read then, and no replica answers it. */
    private function primaryHasTransaction(): bool
    {
        return $this->write->isTransactionActive() || $this->refusesStatements();
    }

    private function getReadConnection(): Connection
    {
        // The invariant of ADR-006: inside a transaction, everything goes to the primary.
        if ($this->primaryOnly || empty($this->reads) || $this->primaryHasTransaction()) {
            return $this->write;
        }

        if ($this->activeReplica === null) {
            $this->activeReplica = $this->reads[array_rand($this->reads)];
        }

        return $this->activeReplica;
    }
}
