<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Core\Cache\CacheProfile;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\Core\Connection\DefaultConnection;
use KaririCode\Database\Core\Middleware\TenancyMiddleware;
use KaririCode\Database\Tests\Support\ArrayCache;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** ADR-010: with the default key, connections that may see other rows never share a cached result. */
#[CoversClass(CacheProfile::class)]
#[CoversClass(ConnectionFactory::class)]
#[CoversClass(DefaultConnection::class)]
#[CoversClass(TenancyMiddleware::class)]
#[Group('fail-closed')]
final class ResultCacheScopeTest extends TestCase
{
    /** @return iterable<string, array{ConnectionParams, ?string}> each differs from self::params() and 'acme' in one point */
    public static function otherConnections(): iterable
    {
        yield 'another server' => [new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:', host: 'replica'), 'acme'];
        yield 'another port' => [new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:', port: 3307), 'acme'];
        yield 'another database' => [new ConnectionParams(driver: 'pdo_sqlite', database: 'file:other?mode=memory'), 'acme'];
        yield 'another user' => [new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:', username: 'reports'), 'acme'];
        yield 'another charset' => [new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:', charset: 'latin1'), 'acme'];
        yield 'another tenant' => [self::params(), 'globex'];
        yield 'no tenant' => [self::params(), null];
    }

    #[DataProvider('otherConnections')]
    #[Test]
    public function aResultIsNotServedToAnotherConnection(ConnectionParams $params, ?string $tenant): void
    {
        $cache = new ArrayCache();

        self::cachedRow(cache: $cache, row: 'first', params: self::params(), tenant: 'acme');

        self::assertSame('second', self::cachedRow(cache: $cache, row: 'second', params: $params, tenant: $tenant));
    }

    #[Test]
    public function connectionsThatSeeTheSameRowsShareTheResult(): void
    {
        $cache = new ArrayCache();

        self::cachedRow(cache: $cache, row: 'first', params: self::params(), tenant: 'acme');

        self::assertSame('first', self::cachedRow(cache: $cache, row: 'second', params: self::params(), tenant: 'acme'));
    }

    private static function params(): ConnectionParams
    {
        return new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:');
    }

    /** What a new session, whose table holds $row, reads through the cache. */
    private static function cachedRow(ArrayCache $cache, string $row, ConnectionParams $params, ?string $tenant): mixed
    {
        $connection = (new ConnectionFactory([new TenancyMiddleware(static fn(): ?string => $tenant)]))->createConnection($params);
        $connection->executeStatement('CREATE TABLE owner (name TEXT)');
        $connection->insert('owner', ['name' => $row]);

        return $connection->executeCacheQuery('SELECT name FROM owner', [], [], new CacheProfile(cache: $cache))->fetchOne();
    }
}
