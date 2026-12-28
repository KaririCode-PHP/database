<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Middleware;

use KaririCode\Database\Contract\Driver;
use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Contract\Middleware;
use KaririCode\Database\Contract\Statement;
use KaririCode\Database\Contract\Result;
use KaririCode\Database\ValueObject\ConnectionParams;

/**
 * Points each new session at the current tenant: SET search_path on
 * PostgreSQL, USE on MySQL, with the schema name quoted. SQLite has no
 * schemas, so nothing runs there.
 *
 * Preconditions: the resolver returns the tenant's schema or database
 * name, or null or '' for none, which leaves the session where the
 * configuration points. It runs on every connect, so it must be cheap. A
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
 *     $factory = new ConnectionFactory([new RetryMiddleware(), new TenancyMiddleware(static fn(): ?string => $tenantContext->schema())]);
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

    /** The schema of the current tenant, or null without one. */
    public function schema(): ?string
    {
        $schema = ($this->schemaResolver)();

        return is_string($schema) && $schema !== '' ? $schema : null;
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
                $conn = $this->inner->connect($params);
                $sql = ($this->statement)($params);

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
