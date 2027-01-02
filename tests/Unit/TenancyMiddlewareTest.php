<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Contract\Driver;
use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Core\Middleware\TenancyMiddleware;
use KaririCode\Database\Core\Platform\PostgreSqlName;
use KaririCode\Database\Exception\DatabaseNotFoundException;
use KaririCode\Database\Exception\ExecutionFailedException;
use KaririCode\Database\Exception\QueryException;
use KaririCode\Database\Exception\UnwritableValueException;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** What a session runs when it opens for a tenant; the servers' side is in tests/Integration/Server. */
#[CoversClass(TenancyMiddleware::class)]
#[CoversClass(PostgreSqlName::class)]
final class TenancyMiddlewareTest extends TestCase
{
    /** @return iterable<string, array{string, ?string, list<string>}> */
    public static function tenants(): iterable
    {
        yield 'PostgreSQL' => ['pdo_pgsql', 'acme', ['SET search_path TO "acme", public']];
        yield 'MySQL' => ['pdo_mysql', 'acme', ['USE `acme`']];
        yield 'a quote stays in the name on PostgreSQL' => ['pdo_pgsql', 'a", public; DROP SCHEMA "b', ['SET search_path TO "a"", public; DROP SCHEMA ""b", public']];
        yield 'a quote stays in the name on MySQL' => ['pdo_mysql', 'a`; DROP DATABASE `b', ['USE `a``; DROP DATABASE ``b`']];
        yield 'SQLite has no schemas' => ['pdo_sqlite', 'acme', []];
        yield 'no tenant' => ['pdo_pgsql', null, []];
        yield 'an empty tenant' => ['pdo_mysql', '', []];
        yield 'MySQL refuses a long name itself' => ['pdo_mysql', str_repeat('x', 65), ['USE `' . str_repeat('x', 65) . '`']];
        yield 'a name without a meaning of its own on MySQL' => ['pdo_mysql', '$user', ['USE `$user`']];
        yield 'characters of three bytes on MySQL' => ['pdo_mysql', 'ế中', ['USE `ế中`']];
    }

    /** @param list<string> $statements */
    #[DataProvider('tenants')]
    #[Test]
    public function aSessionOpensAtTheSchemaOfItsTenant(string $driver, ?string $tenant, array $statements): void
    {
        $executed = [];
        $session = $this->createMock(DriverConnection::class);
        $session->method('exec')->willReturnCallback(static function (string $sql) use (&$executed): int {
            $executed[] = $sql;

            return 0;
        });

        self::assertSame($session, $this->middleware($tenant)->wrap($this->driver($session))->connect(new ConnectionParams(driver: $driver)));
        self::assertSame($statements, $executed);
    }

    /** @return iterable<string, array{string, mixed, list<string>}> */
    public static function sessionsWithoutATenant(): iterable
    {
        yield 'PostgreSQL' => ['pdo_pgsql', true, ['SET search_path TO DEFAULT']];
        yield 'MySQL' => ['pdo_mysql', true, ['USE `shop``s`']];
        yield 'SQLite' => ['pdo_sqlite', true, []];
        yield 'a persistent session with an id' => ['pdo_pgsql', 'reports', ['SET search_path TO DEFAULT']];
        yield 'a session of its own' => ['pdo_pgsql', false, []];
    }

    /**
     * PDO hands a persistent session over as the last request left it.
     *
     * @param list<string> $statements
     */
    #[DataProvider('sessionsWithoutATenant')]
    #[Group('fail-closed')]
    #[Test]
    public function APersistentSessionGoesBackToTheConfiguration(string $driver, mixed $persistent, array $statements): void
    {
        $executed = [];
        $session = $this->createMock(DriverConnection::class);
        $session->method('exec')->willReturnCallback(static function (string $sql) use (&$executed): int {
            $executed[] = $sql;

            return 0;
        });

        $this->middleware(null)->wrap($this->driver($session))->connect(new ConnectionParams(driver: $driver, database: 'shop`s', driverOptions: [\PDO::ATTR_PERSISTENT => $persistent]));
        self::assertSame($statements, $executed);
    }

    /** MySQL has no statement that takes a session back to no database. */
    #[Group('fail-closed')]
    #[Test]
    public function aPersistentSessionOfMySqlNeedsATenantOrADatabase(): void
    {
        $driver = $this->createMock(Driver::class);
        $driver->expects(self::never())->method('connect');

        $this->expectExceptionObject(DatabaseNotFoundException::withoutTenantOrDatabase());
        $this->middleware(null)->wrap($driver)->connect(new ConnectionParams(driver: 'pdo_mysql', driverOptions: [\PDO::ATTR_PERSISTENT => true]));
    }

    /** PDO gives one persistent session to every connection of a process that names the same pool. */
    #[Group('fail-closed')]
    #[Test]
    public function eachTenantHasAPoolOfItsOwn(): void
    {
        $pools = [
            $this->poolOf('acme', true),
            $this->poolOf('globex', true),
            $this->poolOf("acme\0", true),
            $this->poolOf('7', true),
            $this->poolOf('acme', 'reports'),
        ];

        self::assertSame($pools[0], $this->poolOf('acme', true), 'the next connection of the tenant finds its session');
        self::assertCount(5, array_unique($pools));
        // PDO reads a number as the pool without a name, and any other name up to its first NUL.
        self::assertSame([], array_filter($pools, static fn(string $pool): bool => is_numeric($pool) || str_contains($pool, "\0")));
    }

    #[Test]
    public function thePoolIsAllThatChanges(): void
    {
        $params = new ConnectionParams(
            driver: 'pdo_pgsql',
            host: 'db.internal',
            port: 5433,
            database: 'shop',
            username: 'app',
            password: 'fixture',
            charset: 'LATIN1',
            options: ['sslmode' => 'require'],
            driverOptions: [\PDO::ATTR_TIMEOUT => 5, \PDO::ATTR_PERSISTENT => true],
            tlsCaFile: '/etc/ssl/db-ca.pem',
        );
        $received = $this->receivedFor('acme', $params);

        foreach ((new \ReflectionMethod(ConnectionParams::class, '__construct'))->getParameters() as $parameter) {
            $name = $parameter->getName();
            $given = (new \ReflectionProperty(ConnectionParams::class, $name))->getValue($params);
            self::assertTrue(!$parameter->isDefaultValueAvailable() || $parameter->getDefaultValue() !== $given, "the test gives no {$name}");

            if ($name !== 'driverOptions') {
                self::assertSame($given, (new \ReflectionProperty(ConnectionParams::class, $name))->getValue($received), $name);
            }
        }

        self::assertSame(5, $received->driverOptions[\PDO::ATTR_TIMEOUT]);
    }

    /** @return iterable<string, array{string, ?string, array<int, mixed>}> */
    public static function sessionsWithoutAPoolOfTheTenant(): iterable
    {
        yield 'it ends with its connection' => ['pdo_pgsql', 'acme', []];
        yield 'persistence is off' => ['pdo_mysql', 'acme', [\PDO::ATTR_PERSISTENT => false]];
        yield 'no tenant' => ['pdo_pgsql', null, [\PDO::ATTR_PERSISTENT => true]];
        yield 'SQLite has no schemas' => ['pdo_sqlite', 'acme', [\PDO::ATTR_PERSISTENT => true]];
    }

    /** @param array<int, mixed> $driverOptions */
    #[DataProvider('sessionsWithoutAPoolOfTheTenant')]
    #[Test]
    public function otherSessionsOpenAsConfigured(string $driver, ?string $tenant, array $driverOptions): void
    {
        $params = new ConnectionParams(driver: $driver, driverOptions: $driverOptions);

        self::assertSame($params, $this->receivedFor($tenant, $params));
    }

    /** @return iterable<string, array{mixed}> */
    public static function tenantsThatAreNoName(): iterable
    {
        yield 'a number' => [7];
        yield 'zero' => [0];
        yield 'false' => [false];
        yield 'a list' => [['acme']];
        yield 'an object' => [new \ArrayObject()];
    }

    /** Read as "no tenant", it opened the session in the schema of the configuration. */
    #[DataProvider('tenantsThatAreNoName')]
    #[Group('fail-closed')]
    #[Test]
    public function aTenantThatIsNoNameOpensNoSession(mixed $tenant): void
    {
        $driver = $this->createMock(Driver::class);
        $driver->expects(self::never())->method('connect');
        // Through the reflection the closure has no declared type, as the one of an application without static analysis.
        $resolver = (new \ReflectionFunction(static fn(): mixed => $tenant))->getClosure();

        try {
            (new TenancyMiddleware($resolver))->wrap($driver)->connect(new ConnectionParams(driver: 'pdo_pgsql'));
            self::fail('the session opened');
        } catch (DatabaseNotFoundException $e) {
            self::assertSame('[DB_6013] The resolver of the tenant gave a value that is no string.', $e->getMessage());
            self::assertInstanceOf(UnwritableValueException::class, $e->getPrevious());
            self::assertSame(get_debug_type($tenant), $e->getPrevious()->phpType);
        }
    }

    /** @return iterable<string, array{string, string}> the tenant, and the charset of the session */
    public static function namesThatPostgreSqlTakesAsWritten(): iterable
    {
        yield '63 bytes' => [str_repeat('x', 63), 'utf8mb4'];
        yield '63 bytes with characters of two' => [str_repeat('é', 31) . 'x', 'UTF-8'];
        yield 'the other name that PostgreSQL has for UTF-8' => [str_repeat('é', 31) . 'x', 'Unicode'];
        yield 'a quote counts once' => [str_repeat('x', 62) . '"', 'utf8'];
        yield 'the name of the account in capitals' => ['$USER', 'utf8mb4'];
        yield '63 bytes in another charset' => [str_repeat('x', 63), 'LATIN1'];
        yield '21 characters that may take three bytes each' => [str_repeat("\xE9", 21), 'LATIN1'];
    }

    #[DataProvider('namesThatPostgreSqlTakesAsWritten')]
    #[Test]
    public function aNameWithinTheLimitOfPostgreSqlIsSentWhole(string $tenant, string $charset): void
    {
        $session = $this->createMock(DriverConnection::class);
        $session->expects(self::once())->method('exec')->with('SET search_path TO "' . str_replace('"', '""', $tenant) . '", public')->willReturn(0);

        self::assertSame($session, $this->middleware($tenant)->wrap($this->driver($session))->connect(new ConnectionParams(driver: 'pdo_pgsql', charset: $charset)));
    }

    /** @return iterable<string, array{string, string}> the name, and the charset of the session */
    public static function namesThatMySqlReplaces(): iterable
    {
        yield 'an emoji' => ['shop_😀', 'utf8mb4'];
        yield 'an emoji in the shorter UTF-8' => ['shop_😀', 'utf8'];
        yield 'a byte that is no UTF-8' => ["shop\xFF", 'utf8mb4'];
        yield 'a character that is cut' => ["shop\xC3", 'UTF8MB4'];
    }

    /** MySQL would open another database with each of them. */
    #[DataProvider('namesThatMySqlReplaces')]
    #[Group('fail-closed')]
    #[Test]
    public function aNameThatMySqlWouldReplaceOpensNoSession(string $tenant, string $charset): void
    {
        $driver = $this->createMock(Driver::class);
        $driver->expects(self::never())->method('connect');

        try {
            $this->middleware($tenant)->wrap($driver)->connect(new ConnectionParams(driver: 'pdo_mysql', charset: $charset));
            self::fail('the session opened');
        } catch (DatabaseNotFoundException $e) {
            self::assertSame(DatabaseNotFoundException::characterMySqlDrops()->getMessage(), $e->getMessage(), 'the reason');
        }
    }

    #[Test]
    public function aNameInAnotherCharsetIsLeftToMySql(): void
    {
        $session = $this->createMock(DriverConnection::class);
        $session->expects(self::once())->method('exec')->with("USE `jos\xE9`")->willReturn(0);

        $this->middleware("jos\xE9")->wrap($this->driver($session))->connect(new ConnectionParams(driver: 'pdo_mysql', charset: 'latin1'));
    }

    /** @return iterable<string, array{string, string}> the tenant, and the charset of the session */
    public static function namesThatPostgreSqlReplaces(): iterable
    {
        yield '64 bytes' => [str_repeat('x', 64), 'utf8mb4'];
        yield '32 characters of two bytes' => [str_repeat('é', 32), 'utf8mb4'];
        yield '22 characters that may take three bytes each' => [str_repeat("\xE9", 22), 'LATIN1'];
        yield 'the same without a charset' => [str_repeat("\xE9", 22), ''];
        yield 'the name of the account' => ['$user', 'utf8mb4'];
    }

    /** The server would open another schema, so no session is asked for: not a new one, nor the persistent one of a pool. */
    #[DataProvider('namesThatPostgreSqlReplaces')]
    #[Group('fail-closed')]
    #[Test]
    public function aNameThatPostgreSqlWouldReplaceOpensNoSession(string $tenant, string $charset): void
    {
        $driver = $this->createMock(Driver::class);
        $driver->expects(self::never())->method('connect');

        foreach ([false, true] as $persistent) {
            try {
                $this->middleware($tenant)->wrap($driver)->connect(new ConnectionParams(driver: 'pdo_pgsql', charset: $charset, driverOptions: [\PDO::ATTR_PERSISTENT => $persistent]));
                self::fail('the session opened');
            } catch (DatabaseNotFoundException $e) {
                self::assertStringStartsWith('[DB_6013] PostgreSQL ', $e->getMessage(), 'the reason');
            }
        }
    }

    #[Group('fail-closed')]
    #[Test]
    public function ASwitchThatFailsGivesNoSession(): void
    {
        $session = $this->createMock(DriverConnection::class);
        $session->method('exec')->willThrowException(ExecutionFailedException::inDriver());

        $this->expectException(QueryException::class);
        $this->middleware('acme')->wrap($this->driver($session))->connect(new ConnectionParams(driver: 'pdo_mysql'));
    }

    private function poolOf(string $tenant, bool|string $persistent): string
    {
        $pool = $this->receivedFor($tenant, new ConnectionParams(driver: 'pdo_pgsql', driverOptions: [\PDO::ATTR_PERSISTENT => $persistent]))->driverOptions[\PDO::ATTR_PERSISTENT];
        self::assertIsString($pool);

        return $pool;
    }

    /** What the driver gets when a session opens for the tenant. */
    private function receivedFor(?string $tenant, ConnectionParams $params): ConnectionParams
    {
        $received = null;
        $driver = $this->createMock(Driver::class);
        $driver->method('connect')->willReturnCallback(function (ConnectionParams $given) use (&$received): DriverConnection {
            $received = $given;

            return $this->createStub(DriverConnection::class);
        });
        $this->middleware($tenant)->wrap($driver)->connect($params);
        self::assertInstanceOf(ConnectionParams::class, $received);

        return $received;
    }

    private function middleware(?string $tenant): TenancyMiddleware
    {
        return new TenancyMiddleware(static fn(): ?string => $tenant);
    }

    private function driver(DriverConnection $session): Driver
    {
        $driver = $this->createMock(Driver::class);
        $driver->method('connect')->willReturn($session);

        return $driver;
    }
}
