<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Contract\Driver;
use KaririCode\Database\Core\Driver\PdoMySqlDriver;
use KaririCode\Database\Core\Driver\PdoPgSqlDriver;
use KaririCode\Database\DsnParser;
use KaririCode\Database\Enum\TransactionIsolationLevel;
use KaririCode\Database\Exception\ConfigurationException;
use KaririCode\Database\Exception\ConnectionException;
use KaririCode\Database\Core\Platform\MySqlPlatform;
use KaririCode\Database\Core\Platform\PostgreSqlPlatform;
use KaririCode\Database\Core\Platform\SqlitePlatform;
use KaririCode\Database\Core\Type\DateIntervalType;
use KaririCode\Database\Core\Type\DateTimeTzType;
use KaririCode\Database\ValueObject\ConnectionParams;
use KaririCode\Database\ValueObject\PlatformVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * SQL and conversions that only a real server proved wrong, pinned here
 * so they hold where no server runs.
 */
#[CoversClass(MySqlPlatform::class)]
#[CoversClass(PostgreSqlPlatform::class)]
#[CoversClass(SqlitePlatform::class)]
#[CoversClass(DateIntervalType::class)]
#[CoversClass(DateTimeTzType::class)]
#[CoversClass(DsnParser::class)]
#[CoversClass(ConnectionParams::class)]
#[CoversClass(PdoMySqlDriver::class)]
#[CoversClass(PdoPgSqlDriver::class)]
final class DialectAndTypeFixesTest extends TestCase
{
    #[Test]
    public function anUpsertWithOnlyKeyColumnsKeepsTheExistingRow(): void
    {
        self::assertSame(
            'INSERT INTO `tags` (`name`) VALUES (?) ON DUPLICATE KEY UPDATE `name` = `name`',
            self::mySql()->getUpsertSql('tags', ['name'], ['name']),
        );
        self::assertSame(
            'INSERT INTO "tags" ("name") VALUES (?) ON CONFLICT ("name") DO NOTHING',
            (new PostgreSqlPlatform(new PlatformVersion('postgresql', 16)))->getUpsertSql('tags', ['name'], ['name']),
        );
        self::assertSame(
            'INSERT INTO "tags" ("name") VALUES (?) ON CONFLICT ("name") DO NOTHING',
            (new SqlitePlatform(new PlatformVersion('sqlite', 3, 45)))->getUpsertSql('tags', ['name'], ['name']),
        );
        self::assertSame(
            'INSERT INTO "tags" ("name", "n") VALUES (?, ?) ON CONFLICT ("name") DO UPDATE SET "n" = excluded."n"',
            (new SqlitePlatform(new PlatformVersion('sqlite', 3, 45)))->getUpsertSql('tags', ['name', 'n'], ['name']),
        );
    }

    /** Without SESSION the level lasted one transaction while transactionIsolation() kept reporting it. */
    #[Test]
    public function mySqlIsolationAppliesToTheSession(): void
    {
        self::assertSame('SET SESSION TRANSACTION ISOLATION LEVEL SERIALIZABLE', self::mySql()->setTransactionIsolationSql(TransactionIsolationLevel::Serializable));
    }

    /** MariaDB answers NULL to GET_LOCK with a negative timeout. */
    #[Test]
    public function theBlockingLockWaitsWithAPositiveTimeout(): void
    {
        self::assertSame("SELECT GET_LOCK('42', 31536000)", self::mySql()->getAdvisoryLockSql(42));
        self::assertSame("SELECT GET_LOCK('42', 0)", self::mySql()->getTryAdvisoryLockSql(42));
    }

    #[Test]
    public function ANegativeIntervalKeepsItsSign(): void
    {
        $type = new DateIntervalType();
        $interval = new \DateInterval('P1DT2H');
        $interval->invert = 1;

        $stored = $type->convertToDatabaseValue($interval, self::mySql());
        self::assertSame('-P0Y0M1DT2H0M0S', $stored);
        $read = $type->convertToPhpValue($stored, self::mySql());
        self::assertNotNull($read);
        self::assertSame([1, 1, 2], [$read->invert, $read->d, $read->h]);
        self::assertSame(0, $type->convertToPhpValue('P1D', self::mySql())?->invert);
        self::assertSame('VARCHAR(255)', $type->getSqlDeclaration([], new PostgreSqlPlatform(new PlatformVersion('postgresql', 16))));
    }

    #[Test]
    public function mySqlStoresTheInstantInUtc(): void
    {
        $type = new DateTimeTzType();
        $mariaDb = new MySqlPlatform(new PlatformVersion('mariadb', 10, 11));

        self::assertSame('2026-11-27 08:00:00', $type->convertToDatabaseValue(new \DateTimeImmutable('2026-11-27 10:00:00+02:00'), self::mySql()));
        self::assertSame('2026-11-27 08:00:00', $type->convertToDatabaseValue(new \DateTimeImmutable('2026-11-27 10:00:00+02:00'), $mariaDb));
        self::assertSame('2026-11-27T08:00:00+00:00', $type->convertToPhpValue('2026-11-27 08:00:00', self::mySql())?->format(\DATE_ATOM));
        self::assertSame(
            '2026-11-27 10:00:00+02:00',
            $type->convertToDatabaseValue(new \DateTimeImmutable('2026-11-27 10:00:00+02:00'), new SqlitePlatform(new PlatformVersion('sqlite', 3, 45))),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function sqlitePaths(): iterable
    {
        yield 'absolute' => ['sqlite:////var/lib/app/app.db', '/var/lib/app/app.db'];
        yield 'relative' => ['sqlite:///data/app.db', 'data/app.db'];
        yield 'memory' => ['sqlite:///:memory:', ':memory:'];
        yield 'no slash' => ['sqlite:app.db', 'app.db'];
        yield 'server database' => ['mysql://u@db/shop', 'shop'];
    }

    #[DataProvider('sqlitePaths')]
    #[Test]
    public function onlyTheFirstSlashSeparatesThePath(string $dsn, string $database): void
    {
        self::assertSame($database, (new DsnParser())->parse($dsn)->database);
    }

    #[Group('fail-closed')]
    #[Test]
    public function anUnknownDriverIsAConfigurationError(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(6020);

        (new DsnParser(['oracle' => 'pdo_oci']))->parse('oracle://u@db/x')->driverType();
    }

    /** The charset is part of the DSN (MySQL) or of SET NAMES (PostgreSQL): it is checked before connecting. */
    #[TestWith(['utf8;host=evil'])]
    #[TestWith(["utf8' ; DROP TABLE t; --"])]
    #[TestWith(["utf8\n"])]
    #[Test]
    #[Group('fail-closed')]
    public function ACharsetThatCouldAlterTheDsnIsRejectedBeforeConnecting(string $charset): void
    {
        foreach ([new PdoMySqlDriver(), new PdoPgSqlDriver()] as $driver) {
            try {
                $driver->connect(new ConnectionParams(driver: 'pdo_mysql', host: '127.0.0.1', port: 1, charset: $charset));
                self::fail('the charset was accepted');
            } catch (ConfigurationException $e) {
                self::assertSame(6019, $e->getCode());
            }
        }
    }

    /** @return iterable<string, array{0: Driver, 1: string, 2?: string}> the name, and the charset of the session */
    public static function namesADriverCannotCarry(): iterable
    {
        yield 'MySQL, a NUL byte' => [new PdoMySqlDriver(), "shop\0"];
        yield 'PostgreSQL, a NUL byte' => [new PdoPgSqlDriver(), "shop\0"];
        yield 'PostgreSQL, a semicolon' => [new PdoPgSqlDriver(), 'shop;eu'];
        yield 'PostgreSQL, a user' => [new PdoPgSqlDriver(), 'shop user='];
        yield 'PostgreSQL, a password' => [new PdoPgSqlDriver(), 'password=shop'];
        yield 'PostgreSQL, 64 bytes' => [new PdoPgSqlDriver(), str_repeat('x', 64)];
        yield 'PostgreSQL, 32 characters of two bytes' => [new PdoPgSqlDriver(), str_repeat('é', 32)];
        yield 'MySQL, 65 characters of three bytes' => [new PdoMySqlDriver(), str_repeat('ế', 65)];
        yield 'MySQL, 193 bytes' => [new PdoMySqlDriver(), str_repeat('ế', 64) . 'x', 'UTF8'];
        yield 'MySQL, an emoji' => [new PdoMySqlDriver(), 'shop_😀'];
        yield 'MySQL, a byte that is no UTF-8' => [new PdoMySqlDriver(), "shop\xFF"];
    }

    /** PDO would cut or change the name, or leave the configured account out, and the server would open another session. */
    #[DataProvider('namesADriverCannotCarry')]
    #[Test]
    #[Group('fail-closed')]
    public function ADatabaseNameTheDriverWouldChangeIsRefusedBeforeConnecting(Driver $driver, string $database, string $charset = 'utf8mb4'): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(6013);

        // Nothing listens on port 1: a connection attempt would fail with 6010.
        $driver->connect(new ConnectionParams(driver: 'pdo_mysql', host: '127.0.0.1', port: 1, database: $database, charset: $charset));
    }

    /** @return iterable<string, array{0: Driver, 1: string, 2?: string}> the name, and the charset of the session */
    public static function namesWithinTheLimitOfTheServer(): iterable
    {
        yield 'PostgreSQL, 63 bytes' => [new PdoPgSqlDriver(), str_repeat('x', 63)];
        yield 'PostgreSQL, 63 bytes with characters of two' => [new PdoPgSqlDriver(), str_repeat('é', 31) . 'x'];
        yield 'PostgreSQL, a name that is special as a schema only' => [new PdoPgSqlDriver(), '$user'];
        yield 'MySQL, 64 characters of three bytes' => [new PdoMySqlDriver(), str_repeat('ế', 64)];
        yield 'MySQL, a letter in another charset' => [new PdoMySqlDriver(), "jos\xE9", 'latin1'];
        yield 'MySQL, the same in a charset that needs four' => [new PdoMySqlDriver(), str_repeat("\x81\x36\x83\x35", 64), 'gb18030'];
    }

    #[DataProvider('namesWithinTheLimitOfTheServer')]
    #[Test]
    public function ADatabaseNameWithinTheLimitReachesTheConnect(Driver $driver, string $database, string $charset = 'utf8mb4'): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionCode(6010);

        $driver->connect(new ConnectionParams(driver: 'pdo_mysql', host: '127.0.0.1', port: 1, database: $database, charset: $charset));
    }

    private static function mySql(): MySqlPlatform
    {
        return new MySqlPlatform(new PlatformVersion('mysql', 8, 4));
    }
}
