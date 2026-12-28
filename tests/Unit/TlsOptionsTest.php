<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Contract\Exception\Configuration;
use KaririCode\Database\Contract\Driver;
use KaririCode\Database\Core\Driver\PdoMySqlDriver;
use KaririCode\Database\Core\Driver\PdoPgSqlDriver;
use KaririCode\Database\Core\Driver\TlsOptions;
use KaririCode\Database\DsnParser;
use KaririCode\Database\Exception\UnusableTlsOptionException;
use KaririCode\Database\ValueObject\ConnectionParams;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ADR-018: a request for TLS is applied or refused, never dropped. What the
 * servers do with it is in tests/Integration/Server/TlsServerTest.
 */
#[CoversClass(TlsOptions::class)]
#[CoversClass(UnusableTlsOptionException::class)]
#[CoversClass(ConnectionParams::class)]
#[CoversClass(DsnParser::class)]
#[CoversClass(PdoMySqlDriver::class)]
#[CoversClass(PdoPgSqlDriver::class)]
#[Group('fail-closed')]
final class TlsOptionsTest extends TestCase
{
    /** Any readable file stands for the authority's: no driver opens it here. */
    private const string CA = __FILE__;

    /** @return iterable<string, array{array<string, mixed>, ?string, array<string, string>}> */
    public static function postgreSqlRequests(): iterable
    {
        yield 'none' => [[], null, []];
        yield 'other options' => [['charset' => 'utf8', 'application_name' => 'api', 'hassle' => 'x', 'reuse_ssl' => 'x'], null, []];
        yield 'an authority' => [[], self::CA, ['sslmode' => 'verify-full', 'gssencmode' => 'disable', 'sslrootcert' => self::CA]];
        yield 'an authority wins over a weaker mode' => [['sslmode' => 'require', 'sslrootcert' => '/other.pem'], self::CA, ['sslmode' => 'verify-full', 'sslrootcert' => self::CA, 'gssencmode' => 'disable']];
        yield 'an authority wins over Kerberos' => [['gssencmode' => 'require'], self::CA, ['gssencmode' => 'disable', 'sslmode' => 'verify-full', 'sslrootcert' => self::CA]];
        yield 'an authority keeps the client certificate' => [['sslcert' => '/c.pem', 'sslkey' => '/k.pem'], self::CA, ['sslcert' => '/c.pem', 'sslkey' => '/k.pem', 'sslmode' => 'verify-full', 'gssencmode' => 'disable', 'sslrootcert' => self::CA]];
        yield 'the modes that need TLS, as written' => [['sslmode' => 'require'], null, ['sslmode' => 'require', 'gssencmode' => 'disable']];
        yield 'verify-full and its authority' => [['sslmode' => 'verify-full', 'sslrootcert' => 'system'], null, ['sslmode' => 'verify-full', 'sslrootcert' => 'system', 'gssencmode' => 'disable']];
        yield 'a minimum version' => [['sslmode' => 'verify-ca', 'ssl_min_protocol_version' => 'TLSv1.3'], null, ['sslmode' => 'verify-ca', 'ssl_min_protocol_version' => 'TLSv1.3', 'gssencmode' => 'disable']];
        // libpq falls back to plain text without a mode.
        yield 'an authority without a mode' => [['sslrootcert' => '/ca.pem'], null, ['sslrootcert' => '/ca.pem', 'sslmode' => 'verify-full', 'gssencmode' => 'disable']];
        yield 'what refuses a plain session by itself' => [['channel_binding' => 'require', 'gssencmode' => 'require'], null, ['channel_binding' => 'require', 'gssencmode' => 'require']];
        yield 'a mode and channel binding' => [['sslmode' => 'require', 'channel_binding' => 'require'], null, ['sslmode' => 'require', 'channel_binding' => 'require', 'gssencmode' => 'disable']];
        yield 'a mode and Kerberos, as written' => [['sslmode' => 'require', 'gssencmode' => 'require'], null, ['sslmode' => 'require', 'gssencmode' => 'require']];
        yield 'an authority with a mode that asks for nothing' => [['sslmode' => 'prefer', 'sslrootcert' => '/ca.pem'], null, ['sslrootcert' => '/ca.pem', 'sslmode' => 'verify-full', 'gssencmode' => 'disable']];
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, string> $parameters
     */
    #[DataProvider('postgreSqlRequests')]
    #[Test]
    public function aRequestBecomesParametersOfLibpq(array $options, ?string $caFile, array $parameters): void
    {
        self::assertSame($parameters, TlsOptions::forPostgreSql(new ConnectionParams(driver: 'pdo_pgsql', options: $options, tlsCaFile: $caFile)));
    }

    /** @return iterable<string, array{mixed}> */
    public static function valuesThatAskForNothing(): iterable
    {
        foreach (['disable', 'DISABLED', 'allow', 'prefer', 'Preferred', 'false', 'off', 'no', '0', 0, false, null] as $value) {
            yield var_export($value, true) => [$value];
        }
    }

    /** They ask for no more than the driver does by itself, and an application may carry them by habit. */
    #[DataProvider('valuesThatAskForNothing')]
    #[Test]
    public function anOptionThatAsksForNoTlsChangesNothing(mixed $value): void
    {
        $params = new ConnectionParams(driver: 'pdo_mysql', options: ['sslmode' => $value, 'tls' => $value, 'channel_binding' => $value]);

        self::assertSame([], TlsOptions::forPostgreSql($params));
        self::assertSame([\PDO::ATTR_TIMEOUT => 3], TlsOptions::forMySql($params, [\PDO::ATTR_TIMEOUT => 3]));
    }

    #[Test]
    public function anAuthorityVerifiesAMySqlServerWhateverTheAttributesSay(): void
    {
        $params = new ConnectionParams(driver: 'pdo_mysql', tlsCaFile: self::CA);
        $attributes = [\PDO::ATTR_TIMEOUT => 3, Mysql::ATTR_SSL_CA => '/other.pem', Mysql::ATTR_SSL_CAPATH => '/others', Mysql::ATTR_SSL_VERIFY_SERVER_CERT => false, Mysql::ATTR_SSL_CERT => '/c.pem'];

        self::assertSame(
            [\PDO::ATTR_TIMEOUT => 3, Mysql::ATTR_SSL_CA => self::CA, Mysql::ATTR_SSL_CAPATH => '', Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true, Mysql::ATTR_SSL_CERT => '/c.pem'],
            TlsOptions::forMySql($params, $attributes),
        );
        self::assertSame('', TlsOptions::forMySql($params, [])[Mysql::ATTR_SSL_CAPATH] ?? null, 'without it PHP takes the directory of php.ini');
    }

    /** @return iterable<string, array{array<int, mixed>}> */
    public static function mySqlAttributes(): iterable
    {
        yield 'no TLS attribute' => [[\PDO::ATTR_TIMEOUT => 3]];
        yield 'no verification' => [[Mysql::ATTR_SSL_VERIFY_SERVER_CERT => false]];
        yield 'a persistent session in plain text' => [[\PDO::ATTR_PERSISTENT => true]];
        yield 'TLS for a session that is not persistent' => [[\PDO::ATTR_PERSISTENT => false, Mysql::ATTR_SSL_CA => 'x']];

        foreach ([Mysql::ATTR_SSL_CA, Mysql::ATTR_SSL_CAPATH, Mysql::ATTR_SSL_CERT, Mysql::ATTR_SSL_KEY, Mysql::ATTR_SSL_CIPHER] as $attribute) {
            yield "verification with the attribute {$attribute}" => [[Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true, $attribute => 'x']];
        }
    }

    /** @param array<int, mixed> $attributes */
    #[DataProvider('mySqlAttributes')]
    #[Test]
    public function theAttributesOfTheCallerStayAsGiven(array $attributes): void
    {
        self::assertSame($attributes, TlsOptions::forMySql(new ConnectionParams(driver: 'pdo_mysql'), $attributes));
    }

    /** PDO tells persistent sessions apart by this name, and by nothing that says how they travel. */
    #[Test]
    public function aPersistentMySqlSessionOverTlsHasAPoolOfItsOwn(): void
    {
        $persistent = [\PDO::ATTR_PERSISTENT => true];
        $pools = [
            self::poolOf($persistent, self::CA),
            self::poolOf($persistent, dirname(__DIR__, 2) . '/composer.json'),
            self::poolOf([\PDO::ATTR_PERSISTENT => 'reports'], self::CA),
            self::poolOf($persistent + [Mysql::ATTR_SSL_CA => self::CA]),
            self::poolOf($persistent + [Mysql::ATTR_SSL_CA => self::CA, Mysql::ATTR_SSL_VERIFY_SERVER_CERT => false]),
        ];

        self::assertSame($pools, array_unique($pools), 'each transport and each name has its own');
        self::assertSame($pools[0], self::poolOf($persistent, self::CA), 'the next connection of its kind finds the session');
    }

    /** @return iterable<string, array{Driver, ConnectionParams, string}> */
    public static function requestsADriverCannotApply(): iterable
    {
        foreach (['sslmode' => 'require', 'ssl-mode' => 'VERIFY_IDENTITY', 'ssl_ca' => '/ca.pem', 'SSL' => 'true', 'useSSL' => 'true', 'require-tls' => '1', 'enable_ssl' => 'yes', 'verify_ssl' => 1, 'tls' => true, 'tls_ca_file' => '/ca.pem', 'sslcert' => ['x'], 'channel_binding' => 'require', 'gssencmode' => 'require'] as $name => $value) {
            yield "MySQL, {$name}" => [new PdoMySqlDriver(), self::unreachable(options: [$name => $value]), $name];
        }

        yield 'MySQL, verification that starts no TLS' => [new PdoMySqlDriver(), self::unreachable(driverOptions: [Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true]), 'Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT'];

        foreach (['ssl-mode' => 'VERIFY_IDENTITY', 'SSLMODE' => 'require', 'requiressl' => '1', 'ssl' => 'true', 'tls' => 'true', 'tls_ca_file' => '/ca.pem', "sslmode\n" => 'require', 'sslrootcert' => '', 'sslmode' => ['require'], 'sslkey' => 7, 'Channel_Binding' => 'require'] as $name => $value) {
            yield 'PostgreSQL, ' . json_encode($name) => [new PdoPgSqlDriver(), self::unreachable(options: [$name => $value]), $name];
        }

        yield 'PostgreSQL, a path that leaves the account out' => [new PdoPgSqlDriver(), self::unreachable(options: ['sslcert' => '/srv/user=app/c.pem']), 'sslcert'];
        yield 'PostgreSQL, a path that would change' => [new PdoPgSqlDriver(), self::unreachable(options: ['sslkey' => '/srv/a;b.pem']), 'sslkey'];

        foreach (['MySQL' => new PdoMySqlDriver(), 'PostgreSQL' => new PdoPgSqlDriver()] as $server => $driver) {
            yield "{$server}, a missing authority" => [$driver, self::unreachable(caFile: __DIR__ . '/missing.pem'), 'tlsCaFile'];
            yield "{$server}, an empty authority" => [$driver, self::unreachable(caFile: ''), 'tlsCaFile'];
            yield "{$server}, a directory as the authority" => [$driver, self::unreachable(caFile: __DIR__), 'tlsCaFile'];
        }
    }

    #[DataProvider('requestsADriverCannotApply')]
    #[Test]
    public function ARequestTheDriverCannotApplyIsRefusedBeforeConnecting(Driver $driver, ConnectionParams $params, string $option): void
    {
        try {
            $driver->connect($params);
            self::fail('the driver connected');
        } catch (UnusableTlsOptionException $e) {
            self::assertSame([6021, $option], [$e->getCode(), $e->option]);
            self::assertInstanceOf(Configuration::class, $e, 'who runs the application can fix it, and a retry cannot');
            self::assertStringNotContainsString('.pem', $e->getMessage());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function unixSockets(): iterable
    {
        yield 'a directory' => ['/var/run/postgresql'];
        yield 'after a space' => [' /var/run/postgresql'];
        yield 'an abstract name' => ['@postgresql'];
        yield 'one of the hosts' => ['db.example,/var/run/postgresql'];
        yield 'the default socket, last' => ['db.example,'];
        yield 'the default socket, first' => [',db.example'];
        yield 'the default socket, before a space' => ['db.example, '];
        yield 'no host' => [''];
        yield 'an empty host in quotes' => ["''"];
        yield 'in quotes' => ["'/var/run/postgresql'"];
        yield 'behind a backslash' => ['\/var/run/postgresql'];
        yield 'a second host, after ";"' => ['db.example;host=/var/run/postgresql'];
        yield 'a second host, after a space' => ['db.example host=/var/run/postgresql'];
        yield 'a NUL byte, which cuts the parameters off' => ["db.example\0"];
    }

    /** @return iterable<string, array{string}> */
    public static function networkHosts(): iterable
    {
        foreach (['db', 'db-1.example', 'db_1.example', '10.0.0.5', '::1', 'fe80::1%eth0', '[::1]', 'db1.example,10.0.0.5,::1'] as $host) {
            yield $host => [$host];
        }
    }

    #[DataProvider('networkHosts')]
    #[Test]
    public function anAuthorityVerifiesAnyHostOfTheNetwork(string $host): void
    {
        $parameters = TlsOptions::forPostgreSql(new ConnectionParams(driver: 'pdo_pgsql', host: $host, tlsCaFile: self::CA));

        self::assertSame(['sslmode' => 'verify-full', 'gssencmode' => 'disable', 'sslrootcert' => self::CA], $parameters);
    }

    /** libpq has no TLS there: with sslmode=verify-full it opened a session in plain text. */
    #[DataProvider('unixSockets')]
    #[Test]
    public function aUnixSocketOfPostgreSqlTakesNoRequest(string $host): void
    {
        self::assertSame([], TlsOptions::forPostgreSql(new ConnectionParams(driver: 'pdo_pgsql', host: $host, options: ['sslmode' => 'prefer'])));

        foreach (['tlsCaFile' => [], 'sslmode' => ['sslmode' => 'require'], 'gssencmode' => ['gssencmode' => 'require']] as $option => $options) {
            try {
                TlsOptions::forPostgreSql(new ConnectionParams(driver: 'pdo_pgsql', host: $host, options: $options, tlsCaFile: $options === [] ? self::CA : null));
                self::fail("the driver dropped {$option}");
            } catch (UnusableTlsOptionException $e) {
                self::assertSame($option, $e->option);
            }
        }
    }

    #[Test]
    public function ADsnNamesTheAuthority(): void
    {
        $params = (new DsnParser())->parse('pgsql://db.example/shop?tls_ca_file=%2Fetc%2Fssl%2Fdb%20ca.pem&application_name=api');

        self::assertSame('/etc/ssl/db ca.pem', $params->tlsCaFile);
        self::assertSame(['application_name' => 'api'], $params->options, 'the drivers refuse a TLS option left there');
        self::assertSame('/etc/ssl/db ca.pem', $params->__debugInfo()['tlsCaFile']);
        self::assertNull((new DsnParser())->parse('pgsql://db.example/shop')->tlsCaFile);
    }

    /** @return iterable<string, array{string}> */
    public static function authoritiesWithoutAPath(): iterable
    {
        yield 'an unset variable' => ['mysql://127.0.0.1:1/shop?tls_ca_file='];
        yield 'a name alone' => ['mysql://127.0.0.1:1/shop?tls_ca_file'];
        yield 'a list' => ['pgsql://127.0.0.1:1/shop?tls_ca_file[]=/etc/ssl/db-ca.pem'];
    }

    #[DataProvider('authoritiesWithoutAPath')]
    #[Test]
    public function anAuthorityWithoutAPathIsRefused(string $dsn): void
    {
        $params = (new DsnParser())->parse($dsn);
        $driver = $params->driver === 'pdo_mysql' ? new PdoMySqlDriver() : new PdoPgSqlDriver();

        $this->expectException(UnusableTlsOptionException::class);
        $driver->connect($params);
    }

    /** @param array<int, mixed> $attributes */
    private static function poolOf(array $attributes, ?string $caFile = null): string
    {
        $pool = TlsOptions::forMySql(new ConnectionParams(driver: 'pdo_mysql', tlsCaFile: $caFile), $attributes)[\PDO::ATTR_PERSISTENT];
        self::assertIsString($pool);
        self::assertFalse(is_numeric($pool), 'PDO reads a number as yes or no');

        return $pool;
    }

    /**
     * Nothing listens on port 1: a driver that tried to connect would fail with 6010.
     *
     * @param array<string, mixed> $options
     * @param array<int, mixed> $driverOptions
     */
    private static function unreachable(array $options = [], array $driverOptions = [], ?string $caFile = null): ConnectionParams
    {
        return new ConnectionParams(driver: 'pdo_mysql', host: '127.0.0.1', port: 1, options: $options, driverOptions: $driverOptions, tlsCaFile: $caFile);
    }
}
