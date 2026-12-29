<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Core\Cache\CacheProfile;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\Core\Connection\DefaultConnection;
use KaririCode\Database\Core\Connection\ReadWriteConnection;
use KaririCode\Database\Contract\Driver;
use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Contract\Middleware;
use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Contract\Result;
use KaririCode\Database\Contract\Statement;
use KaririCode\Database\Core\Driver\ExceptionConverter\SqliteExceptionConverter;
use KaririCode\Database\Core\Driver\Pdo\PdoConnection;
use KaririCode\Database\Core\Driver\Pdo\PdoStatement;
use KaririCode\Database\Core\Driver\PdoSqliteDriver;
use KaririCode\Database\Enum\ParameterType;
use KaririCode\Database\Event\QueryExecuted;
use KaririCode\Database\Event\TransactionRolledBack;
use KaririCode\Database\Exception\ConnectionException;
use KaririCode\Database\Exception\PlatformException;
use KaririCode\Database\Exception\TransactionException;
use KaririCode\Database\Core\Middleware\LoggingMiddleware;
use KaririCode\Database\Core\Middleware\ProfilingMiddleware;
use KaririCode\Database\Core\Platform\SqlitePlatform;
use KaririCode\Database\Tests\Support\ArrayCache;
use KaririCode\Database\Tests\Support\PhpSettings;
use KaririCode\Database\Tests\Support\RecordingDispatcher;
use KaririCode\Database\Tests\Support\RecordingLogger;
use KaririCode\Database\Tests\Support\Sqlite;
use KaririCode\Database\Core\Type\ScalarValue;
use KaririCode\Database\ValueObject\ConnectionParams;
use KaririCode\Database\ValueObject\PlatformVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

/**
 * Pins what DefaultConnection, its drivers and middleware do around a
 * statement: timings and events, parameter types, result caching,
 * transaction nesting with savepoints, middleware order and driver options.
 */
#[CoversClass(DefaultConnection::class)]
#[CoversClass(ConnectionFactory::class)]
#[CoversClass(LoggingMiddleware::class)]
#[CoversClass(ProfilingMiddleware::class)]
#[CoversClass(PdoStatement::class)]
#[CoversClass(PdoConnection::class)]
#[CoversClass(PdoSqliteDriver::class)]
#[CoversClass(ReadWriteConnection::class)]
final class ConnectionBehaviourTest extends TestCase
{
    private const float MAX_PLAUSIBLE_MS = 10_000.0;

    #[Test]
    public function queriesAndStatementsReportAPlausibleDuration(): void
    {
        $events = new RecordingDispatcher();
        $connection = Sqlite::connection(dispatcher: $events);

        $connection->executeStatement('CREATE TABLE t (id INTEGER)');
        $connection->executeStatement('INSERT INTO t (id) VALUES (?), (?)', [1, 2]);
        $connection->executeQuery('SELECT id FROM t');

        $executed = array_values(array_filter($events->events, static fn(object $e): bool => $e instanceof QueryExecuted));
        self::assertCount(3, $executed);
        self::assertSame(2, $executed[1]->rowCount, 'the statement event carries the affected rows');
        foreach ($executed as $event) {
            self::assertGreaterThanOrEqual(0.0, $event->executionTimeMs);
            self::assertLessThan(self::MAX_PLAUSIBLE_MS, $event->executionTimeMs);
        }
    }

    #[Test]
    public function declaredParameterTypesReachTheDriver(): void
    {
        $connection = Sqlite::connection();

        self::assertSame('integer', $connection->executeQuery('SELECT typeof(?)', [5], [ParameterType::INTEGER->value])->fetchOne());
        self::assertSame('text', $connection->executeQuery('SELECT typeof(?)', [5])->fetchOne());
    }

    #[Test]
    public function theLoggerSeesConnectionDetailsButNotValues(): void
    {
        $logger = new RecordingLogger();
        $connection = Sqlite::connection([new LoggingMiddleware($logger)]);
        $connection->executeQuery('SELECT ? + ?', [1, 2]);

        $connected = self::contexts($logger, 'Database connection established.');
        self::assertCount(1, $connected);
        $context = $connected[0];
        self::assertSame(['driver', 'host', 'port', 'database', 'duration_ms'], array_keys($context));
        self::assertSame(['pdo_sqlite', 'localhost', 3306, ':memory:'], [$context['driver'], $context['host'], $context['port'], $context['database']]);
        self::assertIsFloat($context['duration_ms']);
        self::assertGreaterThanOrEqual(0.0, $context['duration_ms']);
        self::assertLessThan(self::MAX_PLAUSIBLE_MS, $context['duration_ms']);

        $statement = self::lastStatementLog($logger, 'SELECT ? + ?');
        self::assertSame(2, $statement['parameter_count']);
        self::assertGreaterThanOrEqual(0.0, $statement['duration_ms']);
        self::assertLessThan(self::MAX_PLAUSIBLE_MS, $statement['duration_ms']);
    }

    /** The message is fixed, so data cannot forge a line of the log: escaping the context is the formatter's. */
    #[Test]
    public function theMessageOfARecordHoldsNoData(): void
    {
        $logger = new RecordingLogger();
        $connection = Sqlite::connection([new LoggingMiddleware($logger)]);
        $connection->executeQuery("SELECT 1 /*\n[error] forged */");
        $connection->executeStatement("CREATE TABLE t (id INTEGER) /*\n[error] forged */");

        self::assertSame(['Database connection established.', 'Statement executed.'], array_values(array_unique(array_column($logger->records, 1))));
    }

    /** A refused certificate arrives the same way (Server\TlsServerTest). */
    #[Group('fail-closed')]
    #[Test]
    public function theLoggerSeesARefusedConnectionButNotThePassword(): void
    {
        $logger = new RecordingLogger();
        $password = bin2hex(random_bytes(8));
        $params = new ConnectionParams(driver: 'pdo_mysql', host: '127.0.0.1', port: 1, database: 'shop', username: 'app', password: $password); // nothing listens on port 1

        try {
            (new ConnectionFactory([new LoggingMiddleware($logger)]))->createConnection($params);
            self::fail('the server accepted the connection');
        } catch (ConnectionException $e) {
            self::assertCount(1, $logger->records);
            [$level, $message, $context] = $logger->records[0];
            self::assertSame([LogLevel::ERROR, 'Database connection failed.'], [$level, $message]);
            self::assertSame(['driver', 'host', 'port', 'database', 'duration_ms', 'exception'], array_keys($context));
            self::assertSame(['pdo_mysql', '127.0.0.1', 1, 'shop', $e], [$context['driver'], $context['host'], $context['port'], $context['database'], $context['exception']]);
            self::assertGreaterThanOrEqual(0.0, $context['duration_ms']);
            self::assertLessThan(self::MAX_PLAUSIBLE_MS, $context['duration_ms']);
            self::assertStringNotContainsString($password, print_r($context, true));
        }
    }

    #[Test]
    public function theLoggedStatementCountsParametersPassedToExecute(): void
    {
        $logger = new RecordingLogger();
        $driver = (new LoggingMiddleware($logger))->wrap(new PdoSqliteDriver());
        $connection = $driver->connect(new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:'));

        $connection->prepare('SELECT ?, ?, ?')->execute([1, 2, 3]);

        self::assertSame(3, self::lastStatementLog($logger, 'SELECT ?, ?, ?')['parameter_count']);
    }

    /** @return iterable<string, array{Driver}> */
    public static function sqliteDrivers(): iterable
    {
        yield 'alone' => [new PdoSqliteDriver()];
        yield 'with logging' => [(new LoggingMiddleware(new RecordingLogger()))->wrap(new PdoSqliteDriver())];
        yield 'with profiling' => [(new ProfilingMiddleware())->wrap(new PdoSqliteDriver())];
    }

    #[DataProvider('sqliteDrivers')]
    #[Test]
    public function bindingWithoutATypeBindsAString(Driver $driver): void
    {
        $statement = $driver->connect(new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:'))->prepare('SELECT typeof(?)');
        $statement->bindValue(1, 5);

        self::assertSame('text', $statement->execute()->fetchOne());
    }

    #[DataProvider('sqliteDrivers')]
    #[Test]
    public function theIdOfTheLastRowIsThatOfTheSession(Driver $driver): void
    {
        $session = $driver->connect(new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:'));
        $session->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, total INTEGER)');
        $session->exec('INSERT INTO orders (id, total) VALUES (41, 10)');
        $session->prepare('INSERT INTO orders (total) VALUES (?)')->execute([20]);

        self::assertSame('42', $session->lastInsertId());
    }

    /** @return iterable<string, array{mixed, int, string}> */
    public static function parameterTypes(): iterable
    {
        yield 'integer' => [5, ParameterType::INTEGER->value, 'integer'];
        yield 'string' => [5, ParameterType::STRING->value, 'text'];
        yield 'binary' => ['bytes', ParameterType::BINARY->value, 'blob'];
        yield 'boolean' => [true, ParameterType::BOOLEAN->value, 'integer'];
        yield 'null' => [null, ParameterType::NULL->value, 'null'];
        yield 'ascii falls back to string' => [5, ParameterType::ASCII->value, 'text'];
    }

    #[DataProvider('parameterTypes')]
    #[Test]
    public function eachParameterTypeMapsToItsPdoType(mixed $value, int $type, string $sqliteType): void
    {
        $statement = (new PdoSqliteDriver())->connect(new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:'))->prepare('SELECT typeof(?)');
        $statement->bindValue(1, $value, $type);

        self::assertSame($sqliteType, $statement->execute()->fetchOne());
    }

    /** @return iterable<string, array{\Closure(Statement, float): Result}> */
    public static function waysToBindAFloatAsText(): iterable
    {
        $bound = static fn(int ...$type): \Closure => static function (Statement $statement, float $value) use ($type): Result {
            $statement->bindValue(1, $value, ...$type);

            return $statement->execute();
        };

        yield 'without a type' => [$bound()];
        yield 'as a string' => [$bound(ParameterType::STRING->value)];
        yield 'as ASCII' => [$bound(ParameterType::ASCII->value)];
        yield 'as bytes' => [$bound(ParameterType::BINARY->value)];
        yield 'given to execute()' => [static fn(Statement $statement, float $value): Result => $statement->execute([$value])];
    }

    /** @param \Closure(Statement, float): Result $execute */
    #[DataProvider('waysToBindAFloatAsText')]
    #[Test]
    public function aFloatBoundAsTextHasAllItsDigits(\Closure $execute): void
    {
        $statement = (new PdoSqliteDriver())->connect(new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:'))->prepare('SELECT CAST(? AS TEXT)');

        self::assertSame('1234567890123.45', PhpSettings::during(['precision' => '14'], static fn(): mixed => $execute($statement, 1234567890123.45)->fetchOne()));
    }

    /** @return iterable<string, array{ParameterType, int}> */
    public static function typesThatAreNoText(): iterable
    {
        yield 'integer' => [ParameterType::INTEGER, \PDO::PARAM_INT];
        yield 'boolean' => [ParameterType::BOOLEAN, \PDO::PARAM_BOOL];
    }

    /** Each driver of PDO reads a float of these types in its own way, and MySQL sends it as a float. */
    #[DataProvider('typesThatAreNoText')]
    #[Test]
    public function aFloatOfATypeThatIsNoTextReachesPdoAsAFloat(ParameterType $type, int $pdoType): void
    {
        $native = $this->createMock(\PDOStatement::class);
        $native->expects(self::once())->method('bindValue')->with(1, self::identicalTo(2.5), $pdoType)->willReturn(true);

        (new PdoStatement($native, new SqliteExceptionConverter()))->bindValue(1, 2.5, $type->value);
    }

    #[Test]
    public function driverOptionsOverrideTheDefaultsAndForeignKeysAreOn(): void
    {
        $connection = (new PdoSqliteDriver())->connect(new ConnectionParams(
            driver: 'pdo_sqlite',
            database: ':memory:',
            driverOptions: [\PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_NUM],
        ));
        $native = $connection->nativeConnection();

        self::assertInstanceOf(\Pdo\Sqlite::class, $native);
        self::assertSame(\PDO::FETCH_NUM, $native->getAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE));
        self::assertSame(1, ScalarValue::asInt(self::pragma($native, 'foreign_keys'), 'integer'));
    }

    #[Test]
    public function AFileDatabaseUsesWriteAheadLogging(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'kcdb');
        self::assertIsString($file);

        try {
            $native = (new PdoSqliteDriver())->connect(new ConnectionParams(driver: 'pdo_sqlite', database: $file))->nativeConnection();
            self::assertInstanceOf(\PDO::class, $native);
            self::assertSame('wal', self::pragma($native, 'journal_mode'));
        } finally {
            foreach ([$file, "{$file}-wal", "{$file}-shm"] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    #[Test]
    public function theProfileCacheWinsOverTheDefaultCache(): void
    {
        $default = new ArrayCache();
        $own = new ArrayCache();
        $connection = self::connectionWithCache($default);

        $connection->executeCacheQuery('SELECT 1 AS one', [], [], new CacheProfile(cache: $own));

        self::assertCount(1, $own->items);
        self::assertSame([], $default->items);
    }

    #[Test]
    public function onlyACachedQueryReachesTheStore(): void
    {
        $cache = new ArrayCache();
        $connection = self::connectionWithCache($cache);

        $connection->executeQuery('SELECT 7 AS n')->fetchAllAssociative();
        $connection->createQueryBuilder()->select('7')->from('(SELECT 1)')->executeQuery()->fetchOne();
        self::assertSame([], $cache->items);

        $connection->executeCacheQuery('SELECT 7 AS n', [], [], new CacheProfile());
        self::assertCount(1, $cache->items);
    }

    #[Test]
    public function withoutAStoreACacheQueryAsksTheServerEachTime(): void
    {
        $connection = Sqlite::connection();
        $connection->executeStatement('CREATE TABLE prices (price INTEGER)');
        $connection->insert('prices', ['price' => 10]);
        $price = static fn(): mixed => $connection->executeCacheQuery(
            sql: 'SELECT price FROM prices WHERE price > ?',
            params: [5],
            types: [ParameterType::INTEGER->value],
            cacheProfile: new CacheProfile(ttl: 60),
        )->fetchOne();

        self::assertSame(10, $price());
        $connection->executeStatement('UPDATE prices SET price = 20');
        self::assertSame(20, $price());
    }

    #[Test]
    public function ATtlOfZeroCachesWithoutExpiry(): void
    {
        $cache = new ArrayCache();
        $connection = self::connectionWithCache($cache);

        $connection->executeCacheQuery('SELECT 1', [], [], new CacheProfile(ttl: 0));
        self::assertNull($cache->lastTtl);

        $connection->executeCacheQuery('SELECT 2', [], [], new CacheProfile(ttl: 30));
        self::assertSame(30, $cache->lastTtl);
    }

    #[Test]
    public function ACachedResultIsServedWithoutQuerying(): void
    {
        $events = new RecordingDispatcher();
        $cache = new ArrayCache();
        $connection = self::connectionWithCache($cache, $events);
        $profile = new CacheProfile(key: 'rows');

        $first = $connection->executeCacheQuery('SELECT 7 AS n', [], [], $profile)->fetchAllAssociative();
        $second = $connection->executeCacheQuery('SELECT 7 AS n', [], [], $profile)->fetchAllAssociative();

        self::assertSame([['n' => 7]], $first);
        self::assertSame($first, $second);
        self::assertCount(1, array_filter($events->events, static fn(object $e): bool => $e instanceof QueryExecuted));
    }

    #[Test]
    #[Group('fail-closed')]
    public function ATamperedCacheEntryCountsAsAMiss(): void
    {
        $cache = new ArrayCache();
        $cache->items['rows'] = [['n' => 1], 'not a row'];
        $connection = self::connectionWithCache($cache);

        $rows = $connection->executeCacheQuery('SELECT 7 AS n', [], [], new CacheProfile(key: 'rows'))->fetchAllAssociative();

        self::assertSame([['n' => 7]], $rows);
    }

    #[Test]
    public function commitAndRollBackNeedAnActiveTransaction(): void
    {
        $connection = Sqlite::connection();

        foreach (['commit', 'rollBack'] as $method) {
            try {
                $connection->{$method}();
                self::fail("{$method}() without a transaction must fail");
            } catch (TransactionException $e) {
                self::assertSame('noActiveTransaction', self::factoryOf($e));
            }
        }
    }

    #[Test]
    public function commitEndsTheDriverTransaction(): void
    {
        $connection = Sqlite::connection();

        $connection->beginTransaction();
        $connection->commit();
        $connection->beginTransaction();
        $connection->commit();

        self::assertFalse($connection->isTransactionActive());
        $native = $connection->nativeConnection();
        self::assertInstanceOf(\PDO::class, $native);
        self::assertFalse($native->inTransaction());
    }

    #[Test]
    public function nestedTransactionsUseNumberedSavepoints(): void
    {
        $logger = new RecordingLogger();
        $events = new RecordingDispatcher();
        $connection = Sqlite::connection([new LoggingMiddleware($logger)], $events);

        $connection->beginTransaction();
        $connection->beginTransaction();
        $connection->beginTransaction();
        $connection->commit();
        $connection->rollBack();
        $connection->commit();

        $sql = array_values(array_filter(self::loggedSql($logger), static fn(string $s): bool => str_contains($s, 'SAVEPOINT')));
        self::assertSame([
            'SAVEPOINT kariricode_sp_2',
            'SAVEPOINT kariricode_sp_3',
            'RELEASE SAVEPOINT kariricode_sp_3',
            'ROLLBACK TO SAVEPOINT kariricode_sp_2',
        ], $sql);

        $rollbacks = array_values(array_filter($events->events, static fn(object $e): bool => $e instanceof TransactionRolledBack));
        self::assertCount(1, $rollbacks);
        self::assertSame(1, $rollbacks[0]->nestingLevel);
        self::assertTrue($rollbacks[0]->toSavepoint);
    }

    #[Test]
    public function onlyANestedBeginNeedsSavepointSupport(): void
    {
        $driver = (new PdoSqliteDriver())->connect(new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:'));
        $connection = new DefaultConnection($driver, new SqlitePlatform(new PlatformVersion('sqlite', 3, 5)));

        $connection->beginTransaction();
        self::assertSame(1, $connection->transactionNestingLevel());

        $this->expectException(PlatformException::class);
        $connection->beginTransaction();
    }

    #[Test]
    public function transactionalCommitsBeforeReturning(): void
    {
        $connection = Sqlite::connection();
        $connection->executeStatement('CREATE TABLE t (id INTEGER)');

        $result = $connection->transactional(static fn(DefaultConnection $c): int => $c->insert('t', ['id' => 1]));

        self::assertSame(1, $result);
        self::assertFalse($connection->isTransactionActive());
    }

    #[Test]
    public function middlewareRunsInTheOrderGiven(): void
    {
        $calls = new \ArrayObject();
        $recording = static fn(string $label): Middleware => new class ($label, $calls) implements Middleware {
            /** @param \ArrayObject<int, string> $calls */
            public function __construct(private readonly string $label, private readonly \ArrayObject $calls) {}

            #[\Override]
            public function wrap(Driver $driver): Driver
            {
                return new class ($driver, $this->label, $this->calls) implements Driver {
                    /** @param \ArrayObject<int, string> $calls */
                    public function __construct(private readonly Driver $inner, private readonly string $label, private readonly \ArrayObject $calls) {}

                    #[\Override]
                    public function connect(ConnectionParams $params): DriverConnection
                    {
                        $this->calls->append($this->label);

                        return $this->inner->connect($params);
                    }
                };
            }
        };

        Sqlite::connection([$recording('first'), $recording('second')]);

        self::assertSame(['first', 'second'], $calls->getArrayCopy());
    }

    #[Test]
    public function thePlatformVersionIsTheServerVersion(): void
    {
        $connection = Sqlite::connection();
        $reported = $connection->executeQuery('SELECT sqlite_version()')->fetchOne();
        self::assertIsString($reported);
        [$major, $minor, $patch] = array_map(intval(...), explode('.', $reported));

        $version = $connection->platform->version;
        self::assertSame([$major, $minor, $patch], [$version->major, $version->minor, $version->patch]);
    }

    /** @return iterable<string, array{string, mixed, string}> driver, what the server reports, and the version of the platform */
    public static function reportedVersions(): iterable
    {
        yield 'MySQL' => ['pdo_mysql', '8.4.3', 'mysql 8.4.3'];
        yield 'MariaDB' => ['pdo_mysql', '10.11.20-MariaDB-ubu2204', 'mariadb 10.11.20'];
        yield 'PostgreSQL' => ['pdo_pgsql', '16.4', 'postgresql 16.4.0'];
        yield 'PostgreSQL of a distribution' => ['pdo_pgsql', '17.2 (Debian 17.2-1.pgdg120+1)', 'postgresql 17.2.0'];
        yield 'a beta of PostgreSQL' => ['pdo_pgsql', '18beta1', 'postgresql 18.0.0'];
        yield 'a beta of PostgreSQL of a distribution' => ['pdo_pgsql', '18beta1 (Ubuntu 18~beta1-1.pgdg24.04+1)', 'postgresql 18.0.0'];
        yield 'SQLite' => ['pdo_sqlite', '3.45.1', 'sqlite 3.45.1'];
        yield 'a proxy before MySQL' => ['pdo_mysql', 'proxy', 'mysql 0.0.0'];
        yield 'a proxy before MariaDB' => ['pdo_mysql', 'proxy for MariaDB', 'mariadb 0.0.0'];
        yield 'a proxy before PostgreSQL' => ['pdo_pgsql', 'proxy', 'postgresql 0.0.0'];
        yield 'a build of SQLite without a number' => ['pdo_sqlite', 'trunk', 'sqlite 0.0.0'];
    }

    /** Version 0 has only what every version has, so nothing that the server may lack is used. */
    #[DataProvider('reportedVersions')]
    #[Test]
    public function thePlatformHasTheVersionThatTheServerReports(string $driver, mixed $reported, string $version): void
    {
        $native = $this->createStub(\PDO::class);
        $native->method('getAttribute')->willReturn($reported);

        self::assertSame($version, (string) $this->platformOf($driver, $native)->version);
    }

    /** A middleware may bring a session that is not of PDO. */
    #[Test]
    public function aSessionThatIsNotOfPdoHasAnUnknownVersion(): void
    {
        $platform = $this->platformOf('pdo_sqlite', new \stdClass());

        self::assertSame('unknown 0.0.0', (string) $platform->version);
        self::assertSame([false, 999], [$platform->supportsReturning(), $platform->maxPlaceholders()]);
    }

    #[Group('fail-closed')]
    #[Test]
    public function aLockThatSqliteCannotHoldIsRefused(): void
    {
        $connection = Sqlite::connection();
        $locks = [
            static function () use ($connection): void {
                $connection->advisoryLock(7);
            },
            static fn(): bool => $connection->tryAdvisoryLock(7),
        ];

        foreach ($locks as $lock) {
            try {
                $lock();
                self::fail('nobody holds the lock');
            } catch (PlatformException $e) {
                self::assertSame(6083, $e->getCode());
            }
        }

        self::assertFalse($connection->releaseAdvisoryLock(7), 'there is no lock to release');
    }

    #[Group('fail-closed')]
    #[Test]
    public function AMySqlServerThatRefusesTheConnectionIsAConnectionFailure(): void
    {
        try {
            (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_mysql', host: '127.0.0.1', port: 1, database: 'shop'));
            self::fail('expected the connection to fail');
        } catch (ConnectionException $e) {
            self::assertSame(6010, $e->getCode());
        }
    }

    #[Test]
    public function readsStickToThePrimaryAfterAWriteByDefault(): void
    {
        $primary = Sqlite::connection();
        $replica = Sqlite::connection();
        foreach ([$primary, $replica] as $i => $connection) {
            $connection->executeStatement('CREATE TABLE who (name TEXT)');
            $connection->insert('who', ['name' => $i === 0 ? 'primary' : 'replica']);
        }
        $routed = new ReadWriteConnection($primary, [$replica]);

        self::assertSame('replica', $routed->executeQuery('SELECT name FROM who')->fetchOne());
        $routed->executeStatement('UPDATE who SET name = name');
        self::assertSame('primary', $routed->executeQuery('SELECT name FROM who')->fetchOne());
    }

    /** The platform that the factory chooses for a session with this handle. */
    private function platformOf(string $driver, object $native): Platform
    {
        $session = $this->createStub(DriverConnection::class);
        $session->method('nativeConnection')->willReturn($native);
        $server = $this->createStub(Driver::class);
        $server->method('connect')->willReturn($session);
        $middleware = $this->createStub(Middleware::class);
        $middleware->method('wrap')->willReturn($server);

        return (new ConnectionFactory([$middleware]))->createConnection(new ConnectionParams(driver: $driver))->platform;
    }

    private static function connectionWithCache(ArrayCache $cache, ?RecordingDispatcher $events = null): DefaultConnection
    {
        $base = Sqlite::connection();
        $driver = (new PdoSqliteDriver())->connect(new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:'));

        return new DefaultConnection($driver, $base->platform, $events, $cache);
    }

    /** @return array<string, mixed> */
    private static function lastStatementLog(RecordingLogger $logger, string $sql): array
    {
        $found = null;
        foreach (self::contexts($logger, 'Statement executed.') as $context) {
            if (($context['sql'] ?? null) === $sql) {
                $found = $context;
            }
        }
        self::assertNotNull($found, "no log record for {$sql}");

        return $found;
    }

    /** @return list<string> */
    private static function loggedSql(RecordingLogger $logger): array
    {
        $sql = [];
        foreach (self::contexts($logger, 'Statement executed.') as $context) {
            if (is_string($context['sql'] ?? null)) {
                $sql[] = $context['sql'];
            }
        }

        return $sql;
    }

    /** @return list<array<string, mixed>> */
    private static function contexts(RecordingLogger $logger, string $message): array
    {
        $contexts = [];
        foreach ($logger->records as [, $recorded, $data]) {
            if ($recorded !== $message) {
                continue;
            }
            $context = [];
            foreach ($data as $key => $value) {
                if (is_string($key)) {
                    $context[$key] = $value;
                }
            }
            $contexts[] = $context;
        }

        return $contexts;
    }

    private static function pragma(\PDO $pdo, string $name): mixed
    {
        $statement = $pdo->query("PRAGMA {$name}");
        self::assertInstanceOf(\PDOStatement::class, $statement);

        return $statement->fetchColumn();
    }

    private static function factoryOf(TransactionException $e): string
    {
        return $e->getCode() === TransactionException::noActiveTransaction()->getCode() ? 'noActiveTransaction' : 'other';
    }
}
