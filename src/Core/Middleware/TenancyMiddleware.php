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
 * session keeps the tenant it was opened for: open one for each. MySQL
 * refuses a database that does not exist; PostgreSQL does not, and the
 * session then finds only the tables of "public".
 *
 * Thread-safety: holds only the resolver; as safe as the resolver.
 *
 * Side effects: runs one statement per connect.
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
        return new class ($driver, $this->schema(...)) implements Driver {
            /** @param \Closure(): ?string $schemaResolver */
            public function __construct(
                private readonly Driver $inner,
                private readonly \Closure $schemaResolver,
            ) {}

            #[\Override]
            public function connect(ConnectionParams $params): DriverConnection
            {
                $conn = $this->inner->connect($params);

                $schema = ($this->schemaResolver)();

                if ($schema !== null) {
                    $driverType = $params->driverType()->value;
                    // Escape identifiers to prevent SQL injection via schema name
                    $sql = match (true) {
                        str_contains($driverType, 'pgsql') => 'SET search_path TO "' . str_replace('"', '""', $schema) . '", public',
                        str_contains($driverType, 'mysql') => 'USE `' . str_replace('`', '``', $schema) . '`',
                        default => null,
                    };

                    if ($sql !== null) {
                        $conn->exec($sql);
                    }
                }

                return $conn;
            }
        };
    }
}
