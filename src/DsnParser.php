<?php

declare(strict_types=1);

namespace KaririCode\Database;

use KaririCode\Database\Exception\InvalidCharsetException;
use KaririCode\Database\Exception\InvalidDsnException;
use KaririCode\Database\Exception\UnknownDsnSchemeException;
use KaririCode\Database\ValueObject\ConnectionParams;

/**
 * Reads a DATABASE_URL into ConnectionParams, so one environment variable
 * configures a connection: mysql://user:pw@host:3306/shop?charset=utf8mb4.
 * The scheme picks the driver (mysql, mariadb, pgsql, postgres,
 * postgresql, sqlite, or a pdo_* name, plus custom aliases); the user name
 * and password are URL-decoded; the query string gives the charset, the
 * authority of the server's certificate (tls_ca_file) and free options.
 * For SQLite only the first slash after "sqlite://" is a separator:
 * sqlite:////var/app.db is absolute, sqlite:///app.db relative and
 * sqlite:///:memory: in memory.
 *
 * Preconditions: a DSN starts with a scheme; "@", ":", "/", "?", "#", "%"
 * and "+" in a user name or a password are percent-encoded: a raw "+" is
 * read as a space, and a raw "#" in the DSN of a server is refused (6016).
 * The database name of a server is taken as written. A custom alias may map
 * to any name, and an unsupported one fails later, in
 * ConnectionParams::driverType() (6020).
 * So does a TLS option that the driver cannot apply, when it connects
 * (6021). A charset that is not text is refused (6019).
 *
 * Thread-safety: immutable; safe to share.
 *
 * Side effects: none. The password is never part of an error message, and
 * the DSN is left out of the arguments of a stack trace.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\DsnParser;
 *
 * $params = (new DsnParser())->parse('postgres://app%40shop:pw@db.internal/shop');
 *
 * assert($params->driver === 'pdo_pgsql');
 * assert($params->host === 'db.internal' && $params->port === 5432);
 * assert($params->database === 'shop' && $params->username === 'app@shop');
 * ```
 *
 * References: ADR-011 (DSN parser); ADR-018 (verified TLS); SPEC-001 §7.
 *
 * @see https://www.rfc-editor.org/rfc/rfc3986
 *
 * @api
 */
final class DsnParser
{
    private const SCHEME_MAP = [
        'mysql' => 'pdo_mysql',
        'mariadb' => 'pdo_mysql',
        'pgsql' => 'pdo_pgsql',
        'postgres' => 'pdo_pgsql',
        'postgresql' => 'pdo_pgsql',
        'sqlite' => 'pdo_sqlite',
        'pdo_mysql' => 'pdo_mysql',
        'pdo_pgsql' => 'pdo_pgsql',
        'pdo_sqlite' => 'pdo_sqlite',
    ];

    /** @param array<string, string> $customSchemes */
    public function __construct(
        private readonly array $customSchemes = [],
    ) {}

    public function parse(#[\SensitiveParameter] string $dsn): ConnectionParams
    {
        if (preg_match('/\A([a-zA-Z][a-zA-Z0-9+._-]*):/', $dsn, $scheme) !== 1) {
            throw InvalidDsnException::notAUri();
        }

        $driver = $this->resolveDriver(strtolower($scheme[1]));

        return $driver === 'pdo_sqlite'
            ? $this->parseSqlite(substr($dsn, strlen($scheme[0])))
            : $this->parseServer($dsn, $driver);
    }

    private function parseServer(#[\SensitiveParameter] string $dsn, string $driver): ConnectionParams
    {
        // parse_url() rejects an empty authority (mysql:///shop), which means localhost.
        $parts = parse_url((string) preg_replace('#\A([a-zA-Z][a-zA-Z0-9+._-]*:)///#', '$1//localhost/', $dsn));

        if ($parts === false) {
            throw InvalidDsnException::notAUri();
        }

        // What follows a raw "#" is no part of the URI to parse_url(), and a request for TLS would be lost.
        if (isset($parts['fragment'])) {
            throw InvalidDsnException::withFragment();
        }

        $query = [];
        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }

        $caFile = $this->caFile($query);
        unset($query['tls_ca_file']);

        return new ConnectionParams(
            driver: $driver,
            host: $parts['host'] ?? 'localhost',
            port: $parts['port'] ?? $this->defaultPort($driver),
            database: self::withoutFirstSlash($parts['path'] ?? ''),
            username: isset($parts['user']) ? urldecode($parts['user']) : '',
            password: isset($parts['pass']) ? urldecode($parts['pass']) : '',
            charset: $this->charset($query),
            options: $this->options($query),
            tlsCaFile: $caFile,
        );
    }

    /**
     * parse_url() rejects "sqlite:///path" (an empty authority), so the
     * path is read here: "//" is the empty authority, then the first "/".
     */
    private function parseSqlite(string $rest): ConnectionParams
    {
        [$path, $queryString] = array_pad(explode('?', $rest, 2), 2, '');
        $query = [];
        parse_str($queryString, $query);

        return new ConnectionParams(
            driver: 'pdo_sqlite',
            port: 0,
            database: rawurldecode(self::withoutFirstSlash(str_starts_with($path, '//') ? substr($path, 2) : $path)),
            charset: $this->charset($query),
            options: $this->options($query),
        );
    }

    private static function withoutFirstSlash(string $path): string
    {
        return str_starts_with($path, '/') ? substr($path, 1) : $path;
    }

    private function resolveDriver(string $scheme): string
    {
        if (isset($this->customSchemes[$scheme])) {
            return $this->customSchemes[$scheme];
        }

        if (isset(self::SCHEME_MAP[$scheme])) {
            return self::SCHEME_MAP[$scheme];
        }

        throw UnknownDsnSchemeException::withoutDriver();
    }

    private function defaultPort(string $driver): int
    {
        return match ($driver) {
            'pdo_mysql' => 3306,
            'pdo_pgsql' => 5432,
            default => 0,
        };
    }

    /** @param array<array-key, mixed> $query */
    private function charset(array $query): string
    {
        if (!array_key_exists('charset', $query)) {
            return 'utf8mb4';
        }

        return is_string($query['charset']) ? $query['charset'] : throw InvalidCharsetException::ofConnection();
    }

    /**
     * A value that is no path becomes an empty one, which the driver refuses: the DSN asked for TLS.
     *
     * @param array<array-key, mixed> $query
     */
    private function caFile(array $query): ?string
    {
        if (!array_key_exists('tls_ca_file', $query)) {
            return null;
        }

        return is_string($query['tls_ca_file']) ? $query['tls_ca_file'] : '';
    }

    /**
     * Options keyed by name only: parse_str() can produce integer keys.
     *
     * @param array<array-key, mixed> $query
     * @return array<string, mixed>
     */
    private function options(array $query): array
    {
        // The filter keeps the string keys only; Psalm and PHPStan do not narrow the keys that
        // array_filter() keeps with ARRAY_FILTER_USE_KEY (tool limitation, E-077).
        /** @var array<string, mixed> $options */
        $options = array_filter($query, 'is_string', ARRAY_FILTER_USE_KEY);

        return $options;
    }
}
