<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Driver;

use KaririCode\Database\Contract\Driver;
use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Core\Driver\ExceptionConverter\PostgreSqlExceptionConverter;
use KaririCode\Database\Core\Driver\Pdo\PdoConnection;
use KaririCode\Database\Core\Platform\PostgreSqlName;
use KaririCode\Database\Exception\ConnectionFailedException;
use KaririCode\Database\Exception\DatabaseNotFoundException;
use KaririCode\Database\Exception\InvalidCharsetException;
use KaririCode\Database\Exception\UnusableTlsOptionException;
use KaririCode\Database\ValueObject\ConnectionParams;

/**
 * Opens PostgreSQL sessions through pdo_pgsql (Pdo\Pgsql on PHP 8.4):
 * native prepares, exceptions and associative fetches, then sets the
 * client encoding. MySQL's names for UTF-8 (utf8mb4, the ConnectionParams
 * default, and utf8) are sent as UTF8, the only spelling PostgreSQL
 * accepts for it.
 *
 * Preconditions: the host comes from configuration, since who sets it
 * chooses the server. The database name is sent as one quoted value,
 * whatever it holds; one with ";", a NUL byte, "user=" or "password=",
 * which pdo_pgsql cannot carry, is refused (DatabaseNotFoundException),
 * and so is one of more than 63 bytes, which the server would cut. The
 * charset may hold only letters, digits, "-" and "_" (6019); an empty
 * charset keeps the server's client_encoding. tlsCaFile, or the ssl*
 * options of libpq, ask for TLS (ADR-018); one the driver cannot apply is
 * refused (6021), and without any libpq decides (sslmode prefer), which
 * verifies nothing.
 *
 * Thread-safety: stateless; each connect() opens a new session.
 *
 * Side effects: opens a network connection and runs SET NAMES. libpq
 * reports every refused connection as 08006, so the server message tells
 * wrong credentials (6012) and an unknown database (6013) from the rest
 * (6010).
 *
 * Example:
 *
 * ```php
 * // illustrative: needs a running PostgreSQL server and the pdo_pgsql extension
 * use KaririCode\Database\Core\Driver\PdoPgSqlDriver;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $session = (new PdoPgSqlDriver())->connect(new ConnectionParams(
 *     driver: 'pdo_pgsql',
 *     host: 'db',
 *     port: 5432,
 *     database: 'shop',
 *     username: 'app',
 *     password: (string) getenv('DB_PASSWORD'),
 * ));
 *
 * assert($session->prepare('SELECT 1')->execute()->fetchOne() === 1);
 * ```
 *
 * References: ADR-001; ADR-004; ADR-018 (verified TLS); SPEC-001 §3.
 *
 * @see https://www.postgresql.org/docs/current/multibyte.html
 *
 * @api
 */
final class PdoPgSqlDriver implements Driver
{
    /**
     * pdo_pgsql turns every ";" into a space, quoted or not, a NUL byte ends
     * the string, and where it finds "user=" or "password=", quoted or not,
     * it leaves the configured one out.
     */
    private const string NOT_CARRIED = '/[;\0]|user=|password=/';

    #[\Override]
    public function connect(ConnectionParams $params): DriverConnection
    {
        if (preg_match('/\A[a-zA-Z0-9_-]*\z/', $params->charset) !== 1) {
            throw InvalidCharsetException::ofConnection();
        }

        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s%s',
            $params->host,
            $params->port,
            self::databaseValue($params->database),
            self::tlsParameters($params),
        );

        // array_replace() keeps the integer keys of the PDO attributes: the spread (...)
        // renumbered the user's options, which then landed on other attributes.
        $options = array_replace([
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ], $params->driverOptions);
        $converter = new PostgreSqlExceptionConverter();

        try {
            $pdo = class_exists(\Pdo\Pgsql::class)
                ? new \Pdo\Pgsql(dsn: $dsn, username: $params->username, password: $params->password, options: $options)
                : new \PDO(dsn: $dsn, username: $params->username, password: $params->password, options: $options);

            if ($params->charset !== '' && $pdo->exec("SET NAMES '" . self::clientEncoding($params->charset) . "'") === false) {
                throw ConnectionFailedException::toServer();
            }

            return new PdoConnection($pdo, new PostgreSqlExceptionConverter($pdo));
        } catch (\PDOException $e) {
            throw $converter->convertConnectFailure($e);
        }
    }

    /** The name quoted for libpq, so that a space does not start another parameter. */
    private static function databaseValue(string $database): string
    {
        if (preg_match(self::NOT_CARRIED, $database) === 1) {
            throw DatabaseNotFoundException::nameNotSentWhole();
        }

        return self::quoted(PostgreSqlName::whole($database));
    }

    /** They close the string: libpq keeps the last value of a parameter, so nothing before them can undo one. */
    private static function tlsParameters(ConnectionParams $params): string
    {
        $parameters = '';

        foreach (TlsOptions::forPostgreSql($params) as $name => $value) {
            if (preg_match(self::NOT_CARRIED, $value) === 1) {
                throw UnusableTlsOptionException::named($name);
            }

            $parameters .= ";{$name}=" . self::quoted($value);
        }

        return $parameters;
    }

    private static function quoted(string $value): string
    {
        return "'" . addcslashes($value, "'\\") . "'";
    }

    /** utf8mb4 is the default of ConnectionParams; PostgreSQL rejects that name. */
    private static function clientEncoding(string $charset): string
    {
        return in_array(strtolower($charset), ['utf8mb4', 'utf8'], true) ? 'UTF8' : $charset;
    }
}
