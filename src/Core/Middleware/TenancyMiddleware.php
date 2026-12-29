<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Middleware;

use KaririCode\Database\Contract\Driver;
use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Contract\Middleware;
use KaririCode\Database\Contract\Statement;
use KaririCode\Database\Contract\Result;
use KaririCode\Database\Core\Platform\MySqlPlatform;
use KaririCode\Database\Core\Platform\PostgreSqlName;
use KaririCode\Database\Exception\ConfigurationException;
use KaririCode\Database\Exception\TypeConversionException;
use KaririCode\Database\ValueObject\ConnectionParams;

/**
 * Points each new session at the current tenant: SET search_path on
 * PostgreSQL, USE on MySQL, with the schema name quoted. SQLite has no
 * schemas, so nothing runs there.
 *
 * Preconditions: the resolver returns the tenant's schema or database
 * name, or null or '' for none, which leaves the session where the
 * configuration points; anything else, such as a numeric id, is refused
 * before the connect (ConfigurationException 6013). So is a name that
 * PostgreSQL would take for another one: more than 63 bytes, or "$user".
 * That is the limit of a standard build; a server that is built with
 * another one is not covered. A name that MySQL would take for another one
 * is refused too: with a character beyond U+FFFF, such as an emoji, or a
 * byte that is no UTF-8. MySQL and MariaDB refuse a name of more than 64
 * characters themselves.
 *
 * The resolver runs on every connect, so it must be cheap. A session keeps
 * the tenant it was opened for: open one for each, and put no pooler in
 * between that shares a session (PgBouncer's transaction mode). MySQL
 * refuses a database that does not exist; PostgreSQL does not, and the
 * session then finds only the tables of "public".
 *
 * Persistent sessions: with PDO::ATTR_PERSISTENT in the driverOptions each
 * tenant has a pool of its own, so each process keeps one session for each
 * tenant that it served. The server needs that many connections. One of
 * MySQL without a tenant needs the "database" of the configuration to go
 * back to; with neither it is refused before the connect (6013).
 *
 * Thread-safety: holds only the resolver; as safe as the resolver.
 *
 * Side effects: runs one statement per connect; without a tenant, only on
 * a persistent session, which goes back to the configuration.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Core\Middleware\TenancyMiddleware;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $tenant = 'tenant_42';   // in an application, from its list of tenants, for each request
 * $tenancy = new TenancyMiddleware(static function () use (&$tenant): ?string {
 *     return $tenant;
 * });
 *
 * assert($tenancy->schema() === 'tenant_42');
 * $tenant = '';
 * assert($tenancy->schema() === null);   // no tenant: the session stays where configured
 *
 * // PostgreSQL and MySQL sessions are switched on connect; SQLite has no schemas.
 * $connection = (new ConnectionFactory([$tenancy]))
 *     ->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
 * assert($connection->ping());
 * ```
 *
 * References: ADR-002 (innermost, after Retry); ADR-019; SPEC-001 §3.3.
 *
 * @see https://www.postgresql.org/docs/current/ddl-schemas.html#DDL-SCHEMAS-PATH
 *
 * @api
 */
final class TenancyMiddleware implements Middleware
{
    /** @param \Closure(): ?string $schemaResolver Returns current tenant schema or null */
    public function __construct(
        private readonly \Closure $schemaResolver,
    ) {}

    /**
     * The schema of the current tenant, or null without one.
     *
     * @throws ConfigurationException 6013, when the resolver returns no string: read as "no tenant", it would open the configured schema
     */
    public function schema(): ?string
    {
        return self::nameOrNone(($this->schemaResolver)());
    }

    /** The docblock of the constructor names the type of the resolver, and PHP does not check it. */
    private static function nameOrNone(mixed $schema): ?string
    {
        return match (true) {
            $schema === null, $schema === '' => null,
            is_string($schema) => $schema,
            default => throw ConfigurationException::databaseNotFound(TypeConversionException::conversionFailed(phpType: get_debug_type($schema), dbType: 'string')),
        };
    }

    #[\Override]
    public function wrap(Driver $driver): Driver
    {
        return new class ($driver, $this->sessionOfTheTenant(...)) implements Driver {
            /** @param \Closure(ConnectionParams): array{ConnectionParams, ?string} $sessionOfTheTenant */
            public function __construct(
                private readonly Driver $inner,
                private readonly \Closure $sessionOfTheTenant,
            ) {}

            #[\Override]
            public function connect(ConnectionParams $params): DriverConnection
            {
                [$params, $sql] = ($this->sessionOfTheTenant)($params);
                $conn = $this->inner->connect($params);

                if ($sql !== null) {
                    $conn->exec($sql);
                }

                return $conn;
            }
        };
    }

    /** @return array{ConnectionParams, ?string} how the session opens, and the statement that it runs first */
    private function sessionOfTheTenant(ConnectionParams $params): array
    {
        $schema = $this->schema();
        $persistent = (bool) ($params->driverOptions[\PDO::ATTR_PERSISTENT] ?? false);
        $sql = $schema === null && !$persistent ? null : self::statement($params, $schema);

        return [$sql !== null && $schema !== null && $persistent ? self::pooledApart($params, $schema) : $params, $sql];
    }

    /** The statement that points the session at the tenant, or back at the configuration; the name is quoted, so it stays one name. */
    private static function statement(ConnectionParams $params, ?string $schema): ?string
    {
        $driver = $params->driverType()->value;

        return match (true) {
            str_contains($driver, 'pgsql') => 'SET search_path TO ' . ($schema === null ? 'DEFAULT' : PostgreSqlName::searchPath($schema, $params->charset)),
            str_contains($driver, 'mysql') => 'USE `' . str_replace('`', '``', MySqlPlatform::wholeName($schema ?? self::configuredDatabase($params), $params->charset)) . '`',
            default => null,
        };
    }

    /** MySQL has no statement that takes a session back to no database, so one that was moved would stay there. */
    private static function configuredDatabase(ConnectionParams $params): string
    {
        return $params->database === '' ? throw ConfigurationException::databaseNotFound() : $params->database;
    }

    /**
     * PDO gives one persistent session to all connections of a process with the same connection string, account and
     * name of the pool, also while another one uses it. So the name holds the tenant, and the pool that the
     * configuration asks for. PDO ignores a name that is a number and reads another up to its first NUL: hence the hash.
     */
    private static function pooledApart(ConnectionParams $params, string $schema): ConnectionParams
    {
        $pool = 'tenant ' . hash('sha256', serialize([$params->driverOptions[\PDO::ATTR_PERSISTENT] ?? null, $schema]));

        return new ConnectionParams(
            driver: $params->driver,
            host: $params->host,
            port: $params->port,
            database: $params->database,
            username: $params->username,
            password: $params->password,
            charset: $params->charset,
            options: $params->options,
            driverOptions: array_replace($params->driverOptions, [\PDO::ATTR_PERSISTENT => $pool]),
            tlsCaFile: $params->tlsCaFile,
        );
    }
}
