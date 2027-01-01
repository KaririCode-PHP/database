<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Support;

use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Contract\PrimaryConnection;
use KaririCode\Database\Contract\QueryBuilder;
use KaririCode\Database\Contract\Result;
use KaririCode\Database\Core\Cache\CacheProfile;
use KaririCode\Database\Enum\TransactionIsolationLevel;

/** What an application puts around its primary, such as a connection that counts: every call is passed on. */
final readonly class DecoratedPrimary implements PrimaryConnection
{
    public Platform $platform;

    public function __construct(private PrimaryConnection $primary)
    {
        $this->platform = $primary->platform;
    }

    #[\Override]
    public function executeQuery(string $sql, array $params = [], array $types = []): Result
    {
        return $this->primary->executeQuery(sql: $sql, params: $params, types: $types);
    }

    #[\Override]
    public function executeCacheQuery(string $sql, array $params, array $types, CacheProfile $cacheProfile): Result
    {
        return $this->primary->executeCacheQuery(sql: $sql, params: $params, types: $types, cacheProfile: $cacheProfile);
    }

    #[\Override]
    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        return $this->primary->executeStatement(sql: $sql, params: $params, types: $types);
    }

    #[\Override]
    public function beginTransaction(): void
    {
        $this->primary->beginTransaction();
    }

    #[\Override]
    public function commit(): void
    {
        $this->primary->commit();
    }

    #[\Override]
    public function rollBack(): void
    {
        $this->primary->rollBack();
    }

    #[\Override]
    public function transactional(callable $callback): mixed
    {
        return $this->primary->transactional($callback);
    }

    #[\Override]
    public function isTransactionActive(): bool
    {
        return $this->primary->isTransactionActive();
    }

    #[\Override]
    public function transactionNestingLevel(): int
    {
        return $this->primary->transactionNestingLevel();
    }

    #[\Override]
    public function createSavepoint(string $name): void
    {
        $this->primary->createSavepoint($name);
    }

    #[\Override]
    public function releaseSavepoint(string $name): void
    {
        $this->primary->releaseSavepoint($name);
    }

    #[\Override]
    public function rollBackSavepoint(string $name): void
    {
        $this->primary->rollBackSavepoint($name);
    }

    #[\Override]
    public function setTransactionIsolation(TransactionIsolationLevel $level): void
    {
        $this->primary->setTransactionIsolation($level);
    }

    #[\Override]
    public function transactionIsolation(): TransactionIsolationLevel
    {
        return $this->primary->transactionIsolation();
    }

    #[\Override]
    public function advisoryLock(int $key): void
    {
        $this->primary->advisoryLock($key);
    }

    #[\Override]
    public function tryAdvisoryLock(int $key): bool
    {
        return $this->primary->tryAdvisoryLock($key);
    }

    #[\Override]
    public function releaseAdvisoryLock(int $key): bool
    {
        return $this->primary->releaseAdvisoryLock($key);
    }

    #[\Override]
    public function nativeConnection(): object
    {
        return $this->primary->nativeConnection();
    }

    #[\Override]
    public function createQueryBuilder(): QueryBuilder
    {
        return $this->primary->createQueryBuilder();
    }

    #[\Override]
    public function lastInsertId(?string $name = null): string
    {
        return $this->primary->lastInsertId($name);
    }

    #[\Override]
    public function ping(): bool
    {
        return $this->primary->ping();
    }

    #[\Override]
    public function insert(string $table, array $data, array $types = []): int
    {
        return $this->primary->insert(table: $table, data: $data, types: $types);
    }

    #[\Override]
    public function update(string $table, array $data, array $criteria, array $types = []): int
    {
        return $this->primary->update(table: $table, data: $data, criteria: $criteria, types: $types);
    }

    #[\Override]
    public function delete(string $table, array $criteria, array $types = []): int
    {
        return $this->primary->delete(table: $table, criteria: $criteria, types: $types);
    }

    #[\Override]
    public function refusesStatements(): bool
    {
        return $this->primary->refusesStatements();
    }

    #[\Override]
    public function createQueryBuilderFor(Connection $connection): QueryBuilder
    {
        return $this->primary->createQueryBuilderFor($connection);
    }
}
