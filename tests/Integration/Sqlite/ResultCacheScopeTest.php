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
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/kcdb-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm', '.other', '.other-wal', '.other-shm'] as $suffix) {
            if (is_file($this->file . $suffix)) {
                unlink($this->file . $suffix);
            }
        }
    }

    /** @return iterable<string, array{array<string, int|string>, ?string}> each differs from params() and 'acme' in one point */
    public static function otherConnections(): iterable
    {
        yield 'another server' => [['host' => 'replica'], 'acme'];
        yield 'another port' => [['port' => 3307], 'acme'];
        yield 'another database' => [['suffix' => '.other'], 'acme'];
        yield 'another user' => [['username' => 'reports'], 'acme'];
        yield 'another charset' => [['charset' => 'latin1'], 'acme'];
        yield 'another tenant' => [[], 'globex'];
        yield 'no tenant' => [[], null];
    }

    /** @param array<string, int|string> $difference */
    #[DataProvider('otherConnections')]
    #[Test]
    public function aResultIsNotServedToAnotherConnection(array $difference, ?string $tenant): void
    {
        $cache = new ArrayCache();

        self::cachedRow(cache: $cache, row: 'first', params: $this->params(), tenant: 'acme');

        self::assertSame('second', self::cachedRow(cache: $cache, row: 'second', params: $this->params($difference), tenant: $tenant));
    }

    #[Test]
    public function connectionsThatSeeTheSameRowsShareTheResult(): void
    {
        $cache = new ArrayCache();

        self::cachedRow(cache: $cache, row: 'first', params: $this->params(), tenant: 'acme');

        self::assertSame('first', self::cachedRow(cache: $cache, row: 'second', params: $this->params(), tenant: 'acme'));
    }

    /** @return iterable<array{string}> */
    public static function databasesInMemory(): iterable
    {
        foreach ([':memory:', '', '0', 'file::memory:', 'file:shop?mode=memory', 'file:shop?cache=private&mode=memory'] as $database) {
            yield [$database];
        }
    }

    #[DataProvider('databasesInMemory')]
    #[Test]
    public function twoDatabasesInMemoryShareNoResult(string $database): void
    {
        $cache = new ArrayCache();
        $params = new ConnectionParams(driver: 'pdo_sqlite', database: $database);

        self::cachedRow(cache: $cache, row: 'first', params: $params, tenant: null);

        self::assertSame('second', self::cachedRow(cache: $cache, row: 'second', params: $params, tenant: null));
    }

    /** @return iterable<string, array{?string, CacheProfile}> */
    public static function profiles(): iterable
    {
        yield 'the default key' => [null, new CacheProfile(ttl: 60)];
        yield 'the default key of a tenant' => ['acme', new CacheProfile(ttl: 60)];
        yield 'a key of its own' => ['acme', new CacheProfile(ttl: 60, key: 'price-7')];
    }

    #[DataProvider('profiles')]
    #[Test]
    public function anEntryIsDeletedByItsKey(?string $tenant, CacheProfile $settings): void
    {
        $cache = new ArrayCache();
        $profile = new CacheProfile(ttl: $settings->ttl, key: $settings->key, cache: $cache);
        $connection = $this->connect($tenant);
        $sql = 'SELECT price FROM products WHERE id = ?';
        $connection->executeStatement('CREATE TABLE products (id INTEGER, price INTEGER)');
        $connection->insert('products', ['id' => 7, 'price' => 10]);

        self::assertSame(10, $connection->executeCacheQuery($sql, [7], [], $profile)->fetchOne());
        $connection->update('products', ['price' => 20], ['id' => 7]);
        self::assertSame(10, $connection->executeCacheQuery($sql, [7], [], $profile)->fetchOne(), 'a write deletes no entry');

        $key = $this->connect($tenant)->resultCacheKey($sql, [7], [], $profile);
        self::assertSame([$key], array_keys($cache->items), 'another connection of the same scope knows the key');
        self::assertNotSame($profile->key === null, $key === $this->connect('globex')->resultCacheKey($sql, [7], [], $profile), 'another tenant has another key, unless the profile names one');
        $cache->delete($connection->resultCacheKey($sql, [7], [], $profile));

        self::assertSame(20, $connection->executeCacheQuery($sql, [7], [], $profile)->fetchOne());
    }

    /** @return iterable<string, array{list<string>, list<string>}> the calls, or the SQL, that open and undo the transaction */
    public static function transactions(): iterable
    {
        yield 'of the connection' => [['beginTransaction'], ['rollBack']];
        yield 'a nested one' => [['beginTransaction', 'beginTransaction'], ['rollBack', 'rollBack']];
        yield 'written as SQL' => [['BEGIN'], ['ROLLBACK']];
    }

    /**
     * @param list<string> $open
     * @param list<string> $undo
     */
    #[DataProvider('transactions')]
    #[Test]
    public function rowsReadInATransactionStayOutOfTheStore(array $open, array $undo): void
    {
        $cache = new ArrayCache();
        $profile = new CacheProfile(ttl: 60, cache: $cache);
        $connection = $this->connect(null);
        $connection->executeStatement('CREATE TABLE products (id INTEGER, price INTEGER)');
        $prices = static fn(DefaultConnection $c): array => $c->executeCacheQuery('SELECT price FROM products', [], [], $profile)->fetchFirstColumn();

        self::follow($connection, $open);
        $connection->insert('products', ['id' => 7, 'price' => 10]);
        self::assertSame([10], $prices($connection), 'the transaction sees its own rows');
        self::follow($connection, $undo);

        self::assertSame([], $cache->items);
        self::assertSame([], $prices($this->connect(null)));
        self::assertCount(1, $cache->items, 'rows read outside a transaction are stored');
    }

    #[Test]
    public function aTransactionReadsTheEntryThatIsThere(): void
    {
        $profile = new CacheProfile(ttl: 60, cache: new ArrayCache());
        $connection = $this->connect(null);
        $random = static fn(DefaultConnection $c): mixed => $c->executeCacheQuery('SELECT hex(randomblob(16))', [], [], $profile)->fetchOne();
        $stored = $random($connection);

        self::assertSame($stored, $connection->transactional($random));
    }

    /** @param list<string> $steps */
    private static function follow(DefaultConnection $connection, array $steps): void
    {
        foreach ($steps as $step) {
            match ($step) {
                'beginTransaction' => $connection->beginTransaction(),
                'rollBack' => $connection->rollBack(),
                default => $connection->executeStatement($step),
            };
        }
    }

    private function connect(?string $tenant): DefaultConnection
    {
        return (new ConnectionFactory([new TenancyMiddleware(static fn(): ?string => $tenant)]))->createConnection($this->params());
    }

    /** @param array<string, int|string> $difference */
    private function params(array $difference = []): ConnectionParams
    {
        return new ConnectionParams(
            driver: 'pdo_sqlite',
            host: (string) ($difference['host'] ?? 'localhost'),
            port: (int) ($difference['port'] ?? 0),
            database: $this->file . ($difference['suffix'] ?? ''),
            username: (string) ($difference['username'] ?? ''),
            charset: (string) ($difference['charset'] ?? 'utf8mb4'),
        );
    }

    /** What a new session, whose table now holds $row, reads through the cache. */
    private static function cachedRow(ArrayCache $cache, string $row, ConnectionParams $params, ?string $tenant): mixed
    {
        $connection = (new ConnectionFactory([new TenancyMiddleware(static fn(): ?string => $tenant)]))->createConnection($params);
        $connection->executeStatement('DROP TABLE IF EXISTS owner');
        $connection->executeStatement('CREATE TABLE owner (name TEXT)');
        $connection->insert('owner', ['name' => $row]);

        return $connection->executeCacheQuery('SELECT name FROM owner', [], [], new CacheProfile(cache: $cache))->fetchOne();
    }
}
