<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Core\Cache\CacheProfile;
use KaririCode\Database\Event\ConnectionError;
use KaririCode\Database\Event\QueryExecuted;
use KaririCode\Database\Event\TransactionBegun;
use KaririCode\Database\Event\TransactionCommitted;
use KaririCode\Database\Core\Middleware\LoggingMiddleware;
use KaririCode\Database\Core\Middleware\ProfilingMiddleware;
use KaririCode\Database\Exception\QueryException;
use KaririCode\Database\Tests\Support\ArrayCache;
use KaririCode\Database\Tests\Support\RecordingDispatcher;
use KaririCode\Database\Tests\Support\RecordingLogger;
use KaririCode\Database\Tests\Support\Sqlite;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** PSR-16 (cache), PSR-14 (events) and PSR-3 (log) in place of the duck-typed bridges. */
final class PsrPortsTest extends TestCase
{
    #[Test]
    public function resultCacheHitsAfterMissAndKeepsEmptyResults(): void
    {
        $events = new RecordingDispatcher();
        $c = Sqlite::connection([], $events);
        $cache = new ArrayCache();
        $c->executeStatement('CREATE TABLE t (id INTEGER)');
        $profile = new CacheProfile(ttl: 60, cache: $cache);
        $before = $this->queries($events);
        $first = $c->executeCacheQuery('SELECT id FROM t', [], [], $profile)->fetchAllAssociative();
        $second = $c->executeCacheQuery('SELECT id FROM t', [], [], $profile)->fetchAllAssociative();
        self::assertCount(0, $first);
        self::assertCount(0, $second);
        self::assertSame(1, $this->queries($events) - $before, 'a stored empty array is a hit, not a new query');
        self::assertSame(60, $cache->lastTtl);
    }

    #[Test]
    public function eventsGoThroughPsr14(): void
    {
        $events = new RecordingDispatcher();
        $c = Sqlite::connection([], $events);
        $c->beginTransaction();
        $c->executeStatement('CREATE TABLE t (id INTEGER)');
        $c->commit();
        $classes = array_map(fn(object $e): string => $e::class, $events->events);
        self::assertContains(TransactionBegun::class, $classes);
        self::assertContains(TransactionCommitted::class, $classes);
        self::assertLessThan(array_search(TransactionCommitted::class, $classes, true), array_search(TransactionBegun::class, $classes, true));
    }

    #[Test]
    public function loggingMiddlewareNeverLogsParameterValues(): void
    {
        $logger = new RecordingLogger();
        $c = Sqlite::connection([new LoggingMiddleware($logger)]);
        $c->executeQuery('SELECT ? AS secret', ['s3cr3t-value'])->fetchOne();
        self::assertStringNotContainsString('s3cr3t-value', serialize($logger->records));
        $counts = array_column(array_column($logger->records, 2), 'parameter_count');
        self::assertContains(1, $counts);
    }

    /** The exception and the event tell of it, so a log without errors does not mean that nothing failed. */
    #[Test]
    public function aStatementThatFailsLeavesAnEventButNoRecordAndNoProfile(): void
    {
        $logger = new RecordingLogger();
        $profiler = new ProfilingMiddleware();
        $events = new RecordingDispatcher();
        $c = Sqlite::connection([new LoggingMiddleware($logger), $profiler], $events);
        $before = [$logger->records, $profiler->profiles()];

        try {
            $c->executeStatement('DROP TABLE missing');
            self::fail('the statement ran');
        } catch (QueryException $failure) {
            $errors = array_filter($events->events, static fn(object $event): bool => $event instanceof ConnectionError);
            self::assertSame([$failure], array_column($errors, 'exception'));
        }

        self::assertSame($before, [$logger->records, $profiler->profiles()]);
    }

    private function queries(RecordingDispatcher $events): int
    {
        return count(array_filter($events->events, fn(object $e): bool => $e instanceof QueryExecuted));
    }
}
