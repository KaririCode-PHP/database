<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Middleware;

use KaririCode\Database\Contract\Driver;
use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Contract\Middleware;
use KaririCode\Database\Contract\Statement;
use KaririCode\Database\Contract\Result;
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
 * before the connect (ConfigurationException 6013). It runs on every
 * connect, so it must be cheap. A
 * session keeps the tenant it was opened for: open one for each, and put
 * no pooler in between that shares a session (PgBouncer's transaction
 * mode). MySQL refuses a database that does not exist; PostgreSQL does
 * not, and the session then finds only the tables of "public".
 *
 * Thread-safety: holds only the resolver; as safe as the resolver.
 *
 * Side effects: runs one statement per connect; without a tenant, only on
 * a persistent session, which may still hold the tenant of another request.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Core\Middleware\TenancyMiddleware;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $tenant = 'tenant_42';   // in an application, read from the request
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
 * References: ADR-002 (innermost, after Retry); SPEC-001 §2.1.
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
        return new class ($driver, $this->statement(...)) implements Driver {
            /** @param \Closure(ConnectionParams): ?string $statement */
            public function __construct(
                private readonly Driver $inner,
                private readonly \Closure $statement,
            ) {}

            #[\Override]
            public function connect(ConnectionParams $params): DriverConnection
            {
                $sql = ($this->statement)($params);
                $conn = $this->inner->connect($params);

                if ($sql !== null) {
                    $conn->exec($sql);
                }

                return $conn;
            }
        };
    }

    /** The statement that points the session at the tenant, or back at the configuration; the name is quoted, so it stays one name. */
    private function statement(ConnectionParams $params): ?string
    {
        $schema = $this->schema();
        $persistent = (bool) ($params->driverOptions[\PDO::ATTR_PERSISTENT] ?? false);

        if ($schema === null && !$persistent) {
            return null;
        }

        $driver = $params->driverType()->value;

        return match (true) {
            str_contains($driver, 'pgsql') => 'SET search_path TO ' . ($schema === null ? 'DEFAULT' : '"' . str_replace('"', '""', $schema) . '", public'),
            str_contains($driver, 'mysql') => 'USE `' . str_replace('`', '``', $schema ?? $params->database) . '`',
            default => null,
        };
    }
}
