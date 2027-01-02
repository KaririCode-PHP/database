<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Driver;

use KaririCode\Database\Contract\Driver;
use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Core\Driver\ExceptionConverter\MySqlExceptionConverter;
use KaririCode\Database\Core\Driver\Pdo\PdoConnection;
use KaririCode\Database\Core\Platform\MySqlPlatform;
use KaririCode\Database\Exception\DatabaseNotFoundException;
use KaririCode\Database\Exception\InvalidCharsetException;
use KaririCode\Database\ValueObject\ConnectionParams;

/**
 * Opens MySQL and MariaDB sessions through pdo_mysql (Pdo\Mysql on PHP
 * 8.4): native prepares, exceptions, associative fetches and native
 * scalar types, with the user's driverOptions replacing those defaults
 * key by key.
 *
 * Preconditions: the host comes from configuration, since who sets it
 * chooses the server. The database name is sent as one value. One that the
 * driver or MySQL would take for another is refused
 * (DatabaseNotFoundException): with a NUL byte, more than 192 bytes of
 * UTF-8, a character beyond U+FFFF, such as an emoji, or a byte that is no
 * UTF-8. The charset may hold only letters, digits, "-" and "_" (6019),
 * since it is part of the DSN. tlsCaFile, or the ATTR_SSL_* attributes of
 * pdo_mysql, ask for TLS (ADR-018); an option that would be dropped is
 * refused (6021), and without any the session is in plain text.
 *
 * Thread-safety: stateless; each connect() opens a new session.
 *
 * Side effects: opens a network connection. A refused connection becomes
 * a package exception: 1045 and 1044 are credentials (6012), 1049 an
 * unknown database (6013), anything else ConnectionFailedException (6010).
 *
 * Example:
 *
 * ```php
 * // illustrative: needs a running MySQL or MariaDB server
 * use KaririCode\Database\Core\Driver\PdoMySqlDriver;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $session = (new PdoMySqlDriver())->connect(new ConnectionParams(
 *     driver: 'pdo_mysql',
 *     host: 'db',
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
 * @see https://www.php.net/manual/en/ref.pdo-mysql.connection.php
 *
 * @api
 */
final class PdoMySqlDriver implements Driver
{
    /**
     * In UTF-8 the 64 characters that a name may have take no more bytes. MySQL cuts the name in a request to connect
     * there, and what is left may be the name of another database; any other name that is too long it refuses itself.
     */
    private const int MAX_BYTES = 192;

    #[\Override]
    public function connect(ConnectionParams $params): DriverConnection
    {
        if (preg_match('/\A[a-zA-Z0-9_-]*\z/', $params->charset) !== 1) {
            throw InvalidCharsetException::ofConnection();
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $params->host,
            $params->port,
            self::databaseValue($params->database, $params->charset),
            $params->charset,
        );

        // array_replace() keeps the integer keys of the PDO attributes: the spread (...)
        // renumbered the user's options, which then landed on other attributes.
        $options = array_replace([
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::ATTR_STRINGIFY_FETCHES => false,
        ], $params->driverOptions);
        $converter = new MySqlExceptionConverter();

        try {
            $pdo = class_exists(\Pdo\Mysql::class)
                ? new \Pdo\Mysql(dsn: $dsn, username: $params->username, password: $params->password, options: TlsOptions::forMySql($params, $options))
                : new \PDO(dsn: $dsn, username: $params->username, password: $params->password, options: $options);

            return new PdoConnection($pdo, $converter);
        } catch (\PDOException $e) {
            throw $converter->convertConnectFailure($e);
        }
    }

    /** PDO ends a value at ";" and reads ";;" as the character; a NUL byte would cut the DSN short, charset included. */
    private static function databaseValue(string $database, string $charset): string
    {
        $isCut = strlen($database) > self::MAX_BYTES && str_starts_with(strtolower($charset), 'utf8');

        if ($isCut || str_contains($database, "\0")) {
            throw DatabaseNotFoundException::nameNotSentWhole();
        }

        return str_replace(';', ';;', MySqlPlatform::wholeName($database, $charset));
    }
}
