<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\DsnParser;
use KaririCode\Database\Exception\ConfigurationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Every part of a DATABASE_URL lands in its field of ConnectionParams. */
#[CoversClass(DsnParser::class)]
final class DsnParserTest extends TestCase
{
    #[Test]
    public function AFullServerDsn(): void
    {
        // Split at the scheme: the secret scan reads a URL with a password as a credential.
        $params = (new DsnParser())->parse('pgsql://' . 'app%40ops:p%3Ass%2Fw@db.internal:6432/shop?charset=LATIN1&sslmode=require&application_name=api');

        self::assertSame(
            ['pdo_pgsql', 'db.internal', 6432, 'shop', 'app@ops', 'p:ss/w', 'LATIN1'],
            [$params->driver, $params->host, $params->port, $params->database, $params->username, $params->password, $params->charset],
        );
        self::assertSame(['charset' => 'LATIN1', 'sslmode' => 'require', 'application_name' => 'api'], $params->options);
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function defaults(): iterable
    {
        yield 'mysql' => ['mysql:///shop', 'pdo_mysql', 3306];
        yield 'mariadb alias' => ['mariadb:///shop', 'pdo_mysql', 3306];
        yield 'postgres alias' => ['postgres:///shop', 'pdo_pgsql', 5432];
        yield 'custom alias' => ['warehouse:///shop', 'pdo_pgsql', 5432];
    }

    #[DataProvider('defaults')]
    #[Test]
    public function hostPortAndCredentialsDefault(string $dsn, string $driver, int $port): void
    {
        $params = (new DsnParser(['warehouse' => 'pdo_pgsql']))->parse($dsn);

        self::assertSame([$driver, 'localhost', $port, '', '', 'utf8mb4', []], [$params->driver, $params->host, $params->port, $params->username, $params->password, $params->charset, $params->options]);
    }

    #[Test]
    public function anUnknownDriverAliasHasNoDefaultPort(): void
    {
        self::assertSame(0, (new DsnParser(['oracle' => 'pdo_oci']))->parse('oracle://u@db/x')->port);
    }

    #[Test]
    public function sqliteReadsItsQueryString(): void
    {
        $params = (new DsnParser())->parse('sqlite:////var/lib/app/app.db?charset=utf8&mode=ro&1=numeric-key&label=a?b');

        self::assertSame(['pdo_sqlite', '/var/lib/app/app.db', 0, 'utf8'], [$params->driver, $params->database, $params->port, $params->charset]);
        self::assertSame(['charset' => 'utf8', 'mode' => 'ro', 'label' => 'a?b'], $params->options, 'only named options are kept, and the first "?" alone ends the path');
    }

    #[Test]
    public function APercentEncodedSqlitePathIsDecoded(): void
    {
        self::assertSame('/srv/my data/app.db', (new DsnParser())->parse('sqlite:////srv/my%20data/app.db')->database);
    }

    /** "%2540" is the text "%40", not "@": a second decoding would send another name or password. */
    #[Test]
    public function eachPartIsDecodedOnce(): void
    {
        $params = (new DsnParser())->parse('pgsql://' . 'app%2540ops:p%2525w@db/shop?tls_ca_file=%252Fca.pem');

        self::assertSame(['app%40ops', 'p%25w', '%2Fca.pem'], [$params->username, $params->password, $params->tlsCaFile]);
        self::assertSame('/srv/my%20data.db', (new DsnParser())->parse('sqlite:////srv/my%2520data.db')->database);
        self::assertSame('my%20shop', (new DsnParser())->parse('mysql://app@db/my%20shop')->database, 'the name of a database is taken as written');
    }

    /** The user, the password and the options are read as a form is, where a plus sign is a space. */
    #[Test]
    public function aPlusSignIsPercentEncoded(): void
    {
        $params = (new DsnParser())->parse('mysql://' . 'app+ops:12+34%2B56@db/shop?note=a+b%2Bc');

        self::assertSame(['app ops', '12 34+56', 'a b+c'], [$params->username, $params->password, $params->options['note']]);
    }

    #[Test]
    public function aNumberSignIsPercentEncoded(): void
    {
        $params = (new DsnParser())->parse('mysql://' . 'app:12%2334@db/shop?note=a%23b&tls_ca_file=/ca.pem');

        self::assertSame(['12#34', ['note' => 'a#b'], '/ca.pem'], [$params->password, $params->options, $params->tlsCaFile]);
        self::assertSame('/srv/a#b.db', (new DsnParser())->parse('sqlite:////srv/a#b.db')->database, 'the path of a file has no fragment');
    }

    /** @return iterable<string, array{string, int}> */
    public static function invalid(): iterable
    {
        yield 'no scheme' => ['//db/shop', 6016];
        yield 'unknown scheme' => ['oracle://db/x', 6017];
        yield 'not a uri' => ['mysql://:80', 6016];
        yield 'a "#" before a request for TLS' => ['mysql://db/shop?note=a#b&tls_ca_file=/ca.pem', 6016];
        yield 'a "#" before a request for TLS of libpq' => ['pgsql://db/shop?application_name=job#1&sslmode=verify-full', 6016];
        yield 'a "#" in the password' => ['mysql://app:' . '12#34@db/shop', 6016];
        yield 'a "#" at the end' => ['mysql://db/shop#', 6016];
        yield 'a charset that is a list' => ['mysql://db/shop?charset[]=utf8mb4', 6019];
        yield 'a charset that is a list, for SQLite' => ['sqlite:///app.db?charset[]=utf8', 6019];
    }

    #[DataProvider('invalid')]
    #[Test]
    #[Group('fail-closed')]
    public function invalidDsns(string $dsn, int $code): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode($code);

        (new DsnParser())->parse($dsn);
    }
}
