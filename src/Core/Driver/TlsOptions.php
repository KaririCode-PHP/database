<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Driver;

use KaririCode\Database\Exception\UnusableTlsOptionException;
use KaririCode\Database\ValueObject\ConnectionParams;

/**
 * What ConnectionParams ask of the transport, in the terms of each server
 * driver: parameters of a libpq connection string for PostgreSQL, PDO
 * attributes for MySQL. A request for TLS is applied or refused, never
 * dropped: a dropped one connects in plain text, or to a server nobody
 * checked.
 *
 * A request is tlsCaFile, or an option named ssl*, tls*, the same after use,
 * require, enable or verify (useSSL), channel_binding or gssencmode. One set
 * to disable, prefer, false or the like asks for no TLS: it is left out, and
 * the driver keeps its default.
 *
 * Preconditions: tlsCaFile names a readable file. What a driver cannot
 * apply is UnusableTlsOptionException 6021.
 *
 * Thread-safety: stateless.
 *
 * Side effects: checks that the authority's file can be read.
 *
 * Example:
 *
 *     $parameters = TlsOptions::forPostgreSql($params); // ['sslmode' => 'verify-full', 'gssencmode' => 'disable', 'sslrootcert' => '/etc/ssl/db-ca.pem']
 *
 * References: ADR-018 (verified TLS); SPEC-001 §3.2.
 *
 * @see https://www.postgresql.org/docs/current/libpq-ssl.html
 *
 * @internal
 */
final class TlsOptions
{
    /** The names of a request, of any database. */
    private const string REQUEST = '/\A(?:(?:use|require|enable|verify)?[_-]?(?:ssl|tls)|(?:channel_binding|gssencmode)\z)/i';

    /**
     * Those that libpq knows. The last two refuse a plain session by themselves; the others need an sslmode.
     * sslpassword is left out: PHP keeps the connection string in stack traces, and the passphrase with it.
     */
    private const string LIBPQ_PARAMETER = '/\A(?:ssl(?!password\z)[a-z_]+|channel_binding|gssencmode)\z/';

    /** TLS with a verified server. libpq prefers Kerberos encryption where it can have both, whatever the sslmode. */
    private const array VERIFIED = ['sslmode' => 'verify-full', 'gssencmode' => 'disable'];

    /**
     * A host that libpq looks for on the network: names and addresses, nothing else. It has no TLS on a Unix socket
     * (a path, "@name", an empty item of a list) and ignores an sslmode there; a blank, a quote or ";" could hide one.
     */
    private const string NETWORK_HOST = '/\A[\w.:%\[\]-]+(?:,[\w.:%\[\]-]+)*\z/';

    /** The values, in lower case, that ask for no TLS or leave it to the server. */
    private const array NO_REQUEST = ['disable', 'disabled', 'allow', 'prefer', 'preferred', 'false', 'off', 'no', '0'];

    /** mysqlnd starts TLS when one of these is given; the verification attribute alone starts none. */
    private const array STARTS_MYSQL_TLS = [
        \Pdo\Mysql::ATTR_SSL_CA => true,
        \Pdo\Mysql::ATTR_SSL_CAPATH => true,
        \Pdo\Mysql::ATTR_SSL_CERT => true,
        \Pdo\Mysql::ATTR_SSL_KEY => true,
        \Pdo\Mysql::ATTR_SSL_CIPHER => true,
    ];

    private function __construct() {}

    /**
     * The parameters of libpq go to it as written. Without an sslmode it falls back to plain text
     * whatever the other ssl parameters say, so they mean verify-full; an authority always does.
     *
     * @return array<string, string> parameters of the connection string, by name
     */
    public static function forPostgreSql(ConnectionParams $params): array
    {
        $parameters = [];
        $requests = self::requests($params);
        $request = $params->tlsCaFile !== null ? 'tlsCaFile' : array_key_first($requests);

        if ($request !== null && preg_match(self::NETWORK_HOST, $params->host) !== 1) {
            throw UnusableTlsOptionException::named($request);
        }

        foreach ($requests as $name => $value) {
            if (preg_match(self::LIBPQ_PARAMETER, $name) !== 1 || !is_string($value) || $value === '') {
                throw UnusableTlsOptionException::named($name);
            }

            $parameters[$name] = $value;
        }

        $caFile = self::caFile($params);

        if ($caFile !== null) {
            return [...$parameters, ...self::VERIFIED, 'sslrootcert' => $caFile];
        }

        return preg_grep('/\Assl/', array_keys($parameters)) === [] ? $parameters : $parameters + self::VERIFIED;
    }

    /**
     * PDO has no TLS parameter in a MySQL connection string, so an option that asks for one is refused.
     *
     * @param array<int, mixed> $attributes the PDO attributes of the session
     *
     * @return array<int, mixed> the attributes, with those that verify the server when there is an authority
     */
    public static function forMySql(ConnectionParams $params, array $attributes): array
    {
        $request = array_key_first(self::requests($params));

        if ($request !== null) {
            throw UnusableTlsOptionException::named($request);
        }

        // A PHP built with libmysqlclient instead of mysqlnd lacks the attribute, and cannot verify the server.
        $verification = defined('Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT') ? [\Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true] : [];
        $caFile = self::caFile($params, usable: $verification !== []);

        if ($caFile !== null) {
            // Empty, not missing: PHP would then trust the authorities in openssl.capath of php.ini too.
            $attributes = array_replace($attributes, [\Pdo\Mysql::ATTR_SSL_CA => $caFile, \Pdo\Mysql::ATTR_SSL_CAPATH => ''], $verification);
        }

        if (array_intersect_key($attributes, self::STARTS_MYSQL_TLS) !== []) {
            return self::pooledApart($attributes, self::STARTS_MYSQL_TLS + $verification);
        }

        if (array_filter(array_intersect_key($attributes, $verification)) !== []) {
            throw UnusableTlsOptionException::named('Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT');
        }

        return $attributes;
    }

    /**
     * PDO finds a persistent session by the connection string, the account and the name of its pool, and none says
     * how a MySQL session travels: one in plain text was handed to a request for TLS. So the name says it.
     *
     * @param array<int, mixed> $attributes
     * @param array<int, true> $transport the attributes that say how the session travels
     *
     * @return array<int, mixed>
     */
    private static function pooledApart(array $attributes, array $transport): array
    {
        if (!(bool) ($attributes[\PDO::ATTR_PERSISTENT] ?? false)) {
            return $attributes;
        }

        $pool = array_intersect_key($attributes, $transport + [\PDO::ATTR_PERSISTENT => true]);

        return array_replace($attributes, [\PDO::ATTR_PERSISTENT => 'tls ' . serialize($pool)]);
    }

    private static function caFile(ConnectionParams $params, bool $usable = true): ?string
    {
        if ($params->tlsCaFile !== null && !($usable && is_file($params->tlsCaFile) && is_readable($params->tlsCaFile))) {
            throw UnusableTlsOptionException::named('tlsCaFile');
        }

        return $params->tlsCaFile;
    }

    /** @return array<string, mixed> the options that ask for TLS, by name */
    private static function requests(ConnectionParams $params): array
    {
        return array_filter(
            $params->options,
            static fn(mixed $value, int|string $name): bool => preg_match(self::REQUEST, (string) $name) === 1 && !self::asksForNothing($value),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    private static function asksForNothing(mixed $value): bool
    {
        return $value === null || $value === false || is_scalar($value) && in_array(strtolower((string) $value), self::NO_REQUEST, true);
    }
}
