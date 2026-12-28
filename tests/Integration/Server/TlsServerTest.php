<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Server;

use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\Core\Connection\DefaultConnection;
use KaririCode\Database\Core\Type\ScalarValue;
use KaririCode\Database\DsnParser;
use KaririCode\Database\Event\ConnectionError;
use KaririCode\Database\Exception\ConnectionException;
use KaririCode\Database\Tests\Support\RecordingDispatcher;
use KaririCode\Database\ValueObject\ConnectionParams;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ADR-018 against servers with a certificate. `tools/ci/tls-servers.sh
 * start` runs them and gives the variables read here; without those the
 * tests are skipped. The certificate names 127.0.0.1 only, and the server
 * answers on 127.0.0.2 too. It also accepts plain text, so what the session
 * uses is what the client asked for.
 */
#[Group('fail-closed')]
final class TlsServerTest extends TestCase
{
    private const string POSTGRESQL = 'KARIRICODE_DATABASE_PGSQL_TLS_URL';

    private const string MYSQL = 'KARIRICODE_DATABASE_MYSQL_TLS_URL';

    private const string ADDRESS_THE_CERTIFICATE_LACKS = '127.0.0.2';

    /** @return iterable<string, array{string}> */
    public static function servers(): iterable
    {
        yield 'PostgreSQL' => [self::POSTGRESQL];
        yield 'MySQL or MariaDB' => [self::MYSQL];
    }

    #[DataProvider('servers')]
    #[Test]
    public function aServerThatTheAuthoritySignedIsReachedOverTls(string $server): void
    {
        self::assertReachedOverTls(self::params($server, ['tls_ca_file' => self::authority()]));
    }

    #[DataProvider('servers')]
    #[Test]
    public function aServerThatAnotherAuthoritySignedIsRefused(string $server): void
    {
        self::assertRefused(self::params($server, ['tls_ca_file' => self::otherAuthority()]));
    }

    #[DataProvider('servers')]
    #[Test]
    public function aServerWhoseCertificateNamesAnotherHostIsRefused(string $server): void
    {
        $unchecked = self::params($server, host: self::ADDRESS_THE_CERTIFICATE_LACKS);
        self::assertTrue(self::connect($unchecked)->ping(), 'the server answers there, so the refusal is about its name');

        self::assertRefused(self::params($server, ['tls_ca_file' => self::authority()], self::ADDRESS_THE_CERTIFICATE_LACKS));
    }

    /** PDO hands a persistent session over to the next connection that looks the same to it. */
    #[DataProvider('servers')]
    #[Test]
    public function aPersistentSessionThatNobodyVerifiedIsNotHandedOver(string $server): void
    {
        $persistent = [\PDO::ATTR_PERSISTENT => true];
        self::assertTrue(self::connect(self::params($server, driverOptions: $persistent))->ping());

        self::assertReachedOverTls(self::params($server, ['tls_ca_file' => self::authority()], driverOptions: $persistent));
        self::assertRefused(self::params($server, ['tls_ca_file' => self::otherAuthority()], driverOptions: $persistent));
    }

    /** PostgreSQL gives no code for it, and the message of libpq is another one over TLS. */
    #[DataProvider('servers')]
    #[Test]
    public function aSessionThatTheServerClosedIsLost(string $server): void
    {
        $params = self::params($server, ['tls_ca_file' => self::authority()]);
        [$closed, $administrator] = [self::connect($params), self::connect($params)];
        [$ask, $end] = $server === self::POSTGRESQL ? ['SELECT pg_backend_pid()', 'SELECT pg_terminate_backend(%d)'] : ['SELECT CONNECTION_ID()', 'KILL %d'];
        $administrator->executeQuery(sprintf($end, ScalarValue::asInt($closed->executeQuery($ask)->fetchOne(), 'integer')))->free();
        usleep(100_000); // the signal is delivered after the answer

        try {
            $closed->executeQuery('SELECT 1');
            self::fail('the session is still open');
        } catch (ConnectionException $e) {
            self::assertSame(6011, $e->getCode());
        }
    }

    #[Test]
    public function aWeakerSslmodeDoesNotReplaceTheAuthority(): void
    {
        self::assertRefused(self::params(self::POSTGRESQL, ['tls_ca_file' => self::otherAuthority(), 'sslmode' => 'require', 'sslrootcert' => self::authority()]));
    }

    #[Test]
    public function weakerAttributesDoNotReplaceTheAuthority(): void
    {
        self::assertRefused(self::params(self::MYSQL, ['tls_ca_file' => self::otherAuthority()], driverOptions: [
            Mysql::ATTR_SSL_CA => self::authority(),
            Mysql::ATTR_SSL_VERIFY_SERVER_CERT => false,
        ]));
    }

    /** @return iterable<string, array{array<string, string>, bool}> the parameters and whether the session opens; "ca" and "other" stand for the files */
    public static function libpqParameters(): iterable
    {
        yield 'TLS, the server unchecked' => [['sslmode' => 'require'], true];
        yield 'TLS bound to the authentication' => [['sslmode' => 'require', 'channel_binding' => 'require'], true];
        yield 'the authority' => [['sslmode' => 'verify-full', 'sslrootcert' => 'ca'], true];
        yield 'another authority' => [['sslmode' => 'verify-full', 'sslrootcert' => 'other'], false];
        yield 'another authority without a mode' => [['sslrootcert' => 'other'], false];
        yield 'an unknown mode' => [['sslmode' => 'verify'], false];
        yield 'a version the server lacks' => [['sslmode' => 'require', 'ssl_max_protocol_version' => 'TLSv1.1', 'ssl_min_protocol_version' => 'TLSv1'], false];
    }

    /** @param array<string, string> $parameters */
    #[DataProvider('libpqParameters')]
    #[Test]
    public function theParametersOfLibpqAreApplied(array $parameters, bool $opens): void
    {
        if (isset($parameters['sslrootcert'])) {
            $parameters['sslrootcert'] = $parameters['sslrootcert'] === 'ca' ? self::authority() : self::otherAuthority();
        }

        $params = self::params(self::POSTGRESQL, $parameters);
        $opens ? self::assertReachedOverTls($params) : self::assertRefused($params);
    }

    #[DataProvider('servers')]
    #[Test]
    public function ARefusedCertificateIsReported(string $server): void
    {
        $dispatcher = new RecordingDispatcher();

        try {
            (new ConnectionFactory(eventDispatcher: $dispatcher))->createConnection(self::params($server, ['tls_ca_file' => self::otherAuthority()]), 'orders');
            self::fail('the session opened');
        } catch (ConnectionException $e) {
            self::assertCount(1, $dispatcher->events);
            self::assertInstanceOf(ConnectionError::class, $dispatcher->events[0]);
            self::assertSame($e, $dispatcher->events[0]->exception);
        }
    }

    /** php.ini cannot change while PHP runs, so another process connects, with the right authority in its openssl.capath. */
    #[DataProvider('servers')]
    #[Test]
    public function theAuthoritiesOfPhpIniAreNotTrusted(string $server): void
    {
        $directory = self::hashedDirectoryOf(self::authority());

        try {
            self::assertSame('refused 6010', self::connectWithTheAuthoritiesOf($directory, $server, self::otherAuthority()));
            self::assertSame('open', self::connectWithTheAuthoritiesOf($directory, $server, self::authority()));
        } finally {
            foreach (scandir($directory) ?: [] as $file) {
                if (is_file("{$directory}/{$file}")) {
                    unlink("{$directory}/{$file}");
                }
            }
            rmdir($directory);
        }
    }

    /** OpenSSL finds an authority in a directory by the hash of its name. */
    private static function hashedDirectoryOf(string $authority): string
    {
        $certificate = openssl_x509_parse((string) file_get_contents($authority));
        self::assertIsArray($certificate);
        self::assertIsString($certificate['hash']);
        $directory = sys_get_temp_dir() . '/kcdb-' . bin2hex(random_bytes(8));
        mkdir($directory, 0o700);
        copy($authority, "{$directory}/{$certificate['hash']}.0");

        return $directory;
    }

    private static function connectWithTheAuthoritiesOf(string $directory, string $server, string $authority): string
    {
        $child = proc_open(
            [PHP_BINARY, '-d', "openssl.capath={$directory}", dirname(__DIR__, 2) . '/Fixture/connect.php'],
            [1 => ['pipe', 'w']],
            $pipes,
            env_vars: [...getenv(), 'KC_DSN' => self::variable($server) . '?' . http_build_query(['tls_ca_file' => $authority])],
        );
        self::assertIsResource($child);

        return (string) stream_get_contents($pipes[1]);
    }

    /**
     * @param array<string, string> $parameters of the DSN
     * @param array<int, mixed> $driverOptions
     */
    private static function params(string $server, array $parameters = [], ?string $host = null, array $driverOptions = []): ConnectionParams
    {
        $params = (new DsnParser())->parse(self::variable($server) . '?' . http_build_query($parameters));

        return new ConnectionParams(
            driver: $params->driver,
            host: $host ?? $params->host,
            port: $params->port,
            database: $params->database,
            username: $params->username,
            password: $params->password,
            options: $params->options,
            driverOptions: $driverOptions,
            tlsCaFile: $params->tlsCaFile,
        );
    }

    private static function connect(ConnectionParams $params): DefaultConnection
    {
        return (new ConnectionFactory())->createConnection($params);
    }

    private static function assertReachedOverTls(ConnectionParams $params): void
    {
        $connection = self::connect($params);
        // The server's own view of the session: null or empty in plain text.
        $version = $connection->platform->version->isPostgreSql()
            ? $connection->executeQuery('SELECT version FROM pg_stat_ssl WHERE pid = pg_backend_pid()')->fetchOne()
            : $connection->executeQuery("SHOW SESSION STATUS LIKE 'Ssl_version'")->fetchAllNumeric()[0][1] ?? null;

        self::assertContains($version, ['TLSv1.2', 'TLSv1.3']);
    }

    private static function assertRefused(ConnectionParams $params): void
    {
        try {
            self::connect($params);
        } catch (ConnectionException $e) {
            self::assertSame(6010, $e->getCode());

            return;
        }

        self::fail('the session opened');
    }

    private static function authority(): string
    {
        return self::variable('KARIRICODE_DATABASE_TLS_CA_FILE');
    }

    private static function otherAuthority(): string
    {
        return self::variable('KARIRICODE_DATABASE_TLS_OTHER_CA_FILE');
    }

    private static function variable(string $name): string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : self::markTestSkipped("set {$name}, as tools/ci/tls-servers.sh start does, to run these tests");
    }
}
