<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Core\Driver\PdoSqliteDriver;
use KaririCode\Database\Core\Middleware\ProfilingMiddleware;
use KaririCode\Database\Tests\Support\Sqlite;
use KaririCode\Database\ValueObject\ConnectionParams;
use KaririCode\Database\ValueObject\QueryResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** What a profile holds, which SECURITY.md lists for whoever reads one. */
#[CoversClass(ProfilingMiddleware::class)]
#[CoversClass(QueryResult::class)]
final class ProfilingMiddlewareTest extends TestCase
{
    private const float MAX_PLAUSIBLE_MS = 10_000.0;

    /** The connection binds its values one by one, and a profile has those given to execute() only. */
    #[Test]
    public function aProfileHoldsTheStatementsOfAConnectionWithoutTheirValues(): void
    {
        $profiler = new ProfilingMiddleware(slowQueryThresholdMs: 0.0);
        $connection = Sqlite::connection([$profiler]);
        $profiler->reset(); // what the connection asked the server first

        $connection->executeStatement('CREATE TABLE t (name TEXT)');
        $connection->executeStatement('INSERT INTO t (name) VALUES (?), (?)', ['Ana', 'Rui']);
        $names = $connection->executeQuery('SELECT name FROM t WHERE name = ?', ['Rui'])->fetchFirstColumn();

        self::assertSame(['Rui'], $names, 'the values reach the statement');
        self::assertSame(
            [['CREATE TABLE t (name TEXT)', [], 0], ['INSERT INTO t (name) VALUES (?), (?)', [], 2], ['SELECT name FROM t WHERE name = ?', [], 0]],
            array_map(static fn(QueryResult $profile): array => [$profile->sql, $profile->params, $profile->rowCount], $profiler->profiles()),
        );

        foreach ($profiler->profiles() as $profile) {
            self::assertGreaterThanOrEqual(0.0, $profile->executionTimeMs);
            self::assertLessThan(self::MAX_PLAUSIBLE_MS, $profile->executionTimeMs);
        }
    }

    #[Test]
    public function aProfileKeepsTheValuesGivenToExecute(): void
    {
        $profiler = new ProfilingMiddleware();
        $session = $profiler->wrap(new PdoSqliteDriver())->connect(new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:'));

        $session->prepare('SELECT ?')->execute(['Rui']);

        self::assertSame(['Rui'], $profiler->profiles()[0]->params);
    }

    #[Test]
    public function aStatementThatReachesTheThresholdIsReported(): void
    {
        $slow = [];
        $profiler = new ProfilingMiddleware(slowQueryCallback: static function (QueryResult $profile) use (&$slow): void {
            $slow[] = $profile->executionTimeMs;
        });

        foreach ([99.9, 100.0, 100.1] as $ms) {
            $profiler->record(sql: 'SELECT 1', params: [], ms: $ms, rowCount: 1);
        }

        self::assertSame([100.0, 100.1], $slow);
        self::assertCount(3, $profiler->profiles(), 'the others are kept too');
    }
}
