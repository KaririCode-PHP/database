<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Core\Connection\ConnectionRegistry;
use KaririCode\Database\Core\Driver\PdoPgSqlDriver;
use KaririCode\Database\Core\Driver\TlsOptions;
use KaririCode\Database\DsnParser;
use KaririCode\Database\Exception\ConfigurationException;
use KaririCode\Database\Exception\UnusableTlsOptionException;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A DSN carries the password of the database, so it stays out of the
 * arguments of a stack trace and out of a dump of the registry. The
 * passwords are made when the test runs, and the URLs are split at the
 * scheme: the secret scan reads a URL with a password as a credential.
 */
#[CoversClass(DsnParser::class)]
#[CoversClass(ConnectionRegistry::class)]
#[CoversClass(ConnectionParams::class)]
#[CoversClass(TlsOptions::class)]
#[Group('fail-closed')]
final class CredentialExposureTest extends TestCase
{
    private string|false $ignoreArguments = false;

    protected function setUp(): void
    {
        // The value of php.ini-development: a trace records the arguments of each call.
        $this->ignoreArguments = ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', (string) $this->ignoreArguments);
    }

    /** @return iterable<string, array{string}> */
    public static function rejectedDsns(): iterable
    {
        yield 'an unknown scheme' => ['oracle://' . 'app:%s@db.example/shop'];
        yield 'a URI without a host' => ['mysql://' . 'app:%s@:80'];
        yield 'no scheme' => ['app:%s@db.example/shop'];
    }

    #[DataProvider('rejectedDsns')]
    #[Test]
    public function ARejectedDsnStaysOutOfTheStackTrace(string $dsn): void
    {
        $password = bin2hex(random_bytes(8));
        $registry = new ConnectionRegistry(['default' => sprintf($dsn, $password)]);

        try {
            $registry->get('default');
            self::fail('the DSN was accepted');
        } catch (ConfigurationException $e) {
            self::assertNotSame([], self::argumentsOfThePackage($e), 'the trace records arguments');
            self::assertStringNotContainsString($password, print_r(self::argumentsOfThePackage($e), true));
            self::assertStringNotContainsString($password, $e->getMessage());
        }
    }

    #[Test]
    public function theConfigurationsStayOutOfTheTraceOfAFailedRegistry(): void
    {
        $password = bin2hex(random_bytes(8));

        try {
            (new \ReflectionClass(ConnectionRegistry::class))->newInstance(['default' => 'mysql://' . "app:{$password}@db.example/shop"], new \stdClass());
            self::fail('a factory of another type was accepted');
        } catch (\TypeError $e) {
            self::assertStringNotContainsString($password, print_r(self::argumentsOfThePackage($e), true));
        }
    }

    #[Test]
    public function ADumpOfTheRegistryNamesTheConnectionsOnly(): void
    {
        $password = bin2hex(random_bytes(8));
        $registry = new ConnectionRegistry([
            'default' => 'sqlite:///:memory:',
            'reporting' => 'pgsql://' . "app:{$password}@db.example/shop",
            'archive' => new ConnectionParams(driver: 'pdo_mysql', password: $password),
        ]);
        $registry->get('default');

        ob_start();
        var_dump($registry);
        $dump = (string) ob_get_clean();

        self::assertStringNotContainsString($password, $dump);
        self::assertStringNotContainsString($password, print_r($registry, true));
        self::assertSame(['configured' => ['default', 'reporting', 'archive'], 'open' => ['default']], $registry->__debugInfo());
    }

    #[Test]
    public function ADumpOfTheParametersMasksThePassword(): void
    {
        $password = bin2hex(random_bytes(8));
        $params = new ConnectionParams(driver: 'pdo_mysql', host: 'db.example', port: 3307, database: 'shop', username: 'app', password: $password, charset: 'utf8', options: ['sslpassword' => $password], driverOptions: [\PDO::ATTR_TIMEOUT => $password], tlsCaFile: '/ca.pem');

        self::assertStringNotContainsString($password, print_r($params, true));
        self::assertSame(
            ['driver' => 'pdo_mysql', 'host' => 'db.example', 'port' => 3307, 'database' => 'shop', 'username' => 'app', 'password' => '********', 'charset' => 'utf8', 'tlsCaFile' => '/ca.pem'],
            $params->__debugInfo(),
            'the options may hold a secret too, so the dump leaves them out',
        );
        self::assertSame($password, $params->password, 'the driver reads it');
    }

    /** PDO hides its password from a trace, and shows the connection string that would carry this one. */
    #[Test]
    public function thePassphraseOfAClientKeyIsRefusedInsteadOfShown(): void
    {
        $passphrase = bin2hex(random_bytes(8));
        $params = new ConnectionParams(driver: 'pdo_pgsql', host: '127.0.0.1', port: 1, options: ['sslkey' => '/k.pem', 'sslpassword' => $passphrase]);

        try {
            (new PdoPgSqlDriver())->connect($params);
            self::fail('the driver connected');
        } catch (UnusableTlsOptionException $e) {
            self::assertSame('sslpassword', $e->option);
            self::assertStringNotContainsString($passphrase, print_r([self::argumentsOfThePackage($e), $e->getMessage(), $params], true));
        }
    }

    /** @return list<mixed> the arguments of the calls into src/ */
    private static function argumentsOfThePackage(\Throwable $e): array
    {
        $arguments = [];

        foreach ($e->getTrace() as $frame) {
            $class = $frame['class'] ?? '';

            if (str_starts_with($class, 'KaririCode\\Database\\') && !str_starts_with($class, 'KaririCode\\Database\\Tests\\')) {
                $arguments = [...$arguments, ...($frame['args'] ?? [])];
            }
        }

        return $arguments;
    }
}
