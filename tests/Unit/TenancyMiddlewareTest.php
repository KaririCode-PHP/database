<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Contract\Driver;
use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Core\Middleware\TenancyMiddleware;
use KaririCode\Database\Exception\QueryException;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** What a session runs when it opens for a tenant; the servers' side is in tests/Integration/Server. */
#[CoversClass(TenancyMiddleware::class)]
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

    #[Group('fail-closed')]
    #[Test]
    public function ASwitchThatFailsGivesNoSession(): void
    {
        $session = $this->createMock(DriverConnection::class);
        $session->method('exec')->willThrowException(QueryException::executeFailed());

        $this->expectException(QueryException::class);
        $this->middleware('acme')->wrap($this->driver($session))->connect(new ConnectionParams(driver: 'pdo_mysql'));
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
