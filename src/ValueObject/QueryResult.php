<?php

declare(strict_types=1);

namespace KaririCode\Database\ValueObject;

/**
 * One statement as ProfilingMiddleware recorded it: SQL, the parameters
 * passed to execute(), duration in milliseconds and row count.
 *
 * Preconditions: values bound one by one are not in $params.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Core\Middleware\ProfilingMiddleware;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $profiler = new ProfilingMiddleware();
 * $connection = (new ConnectionFactory([$profiler]))
 *     ->createConnection(new ConnectionParams('pdo_sqlite'));
 * $connection->executeQuery('SELECT ?', [7]);
 *
 * [$profile] = $profiler->profiles();
 *
 * assert($profile->sql === 'SELECT ?' && $profile->rowCount >= 0);
 * assert($profile->params === []);   // the connection binds values one by one
 * assert($profile->executionTimeMs >= 0.0);
 * ```
 *
 * References: ADR-002; SPEC-001 §2.1.
 *
 * @see https://www.php.net/manual/en/function.hrtime.php
 *
 * @api
 */
final readonly class QueryResult
{
    /**
     * @param array<int|string, mixed> $params
     */
    public function __construct(
        public string $sql,
        public array $params,
        public float $executionTimeMs,
        public int $rowCount,
    ) {}
}
