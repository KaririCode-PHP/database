<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Connection;

use KaririCode\Database\Contract\Driver;
use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Contract\Middleware;
use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Core\Driver\PdoMySqlDriver;
use KaririCode\Database\Core\Driver\PdoPgSqlDriver;
use KaririCode\Database\Core\Driver\PdoSqliteDriver;
use KaririCode\Database\Core\Middleware\TenancyMiddleware;
use KaririCode\Database\Enum\DriverType;
use KaririCode\Database\Event\ConnectionError;
use KaririCode\Database\Event\ConnectionEstablished;
use KaririCode\Database\Exception\DatabaseException;
use KaririCode\Database\Core\Platform\MySqlPlatform;
use KaririCode\Database\Core\Platform\PostgreSqlPlatform;
use KaririCode\Database\Core\Platform\SqlitePlatform;
use KaririCode\Database\Core\Type\ScalarValue;
use KaririCode\Database\ValueObject\ConnectionParams;
use KaririCode\Database\ValueObject\PlatformVersion;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Builds a ready DefaultConnection from ConnectionParams: picks the PDO
 * driver for the driver name, wraps it in the middleware stack, opens the
 * session, detects the server version (MySQL or MariaDB, PostgreSQL,
 * SQLite) for the platform, and reports the connect as an event.
 *
 * Preconditions: middlewares are listed outermost first; ADR-002 asks for
 * Logging, Profiling, Retry, Tenancy, so a retried connect re-runs the
 * tenant switch. The driver name is pdo_mysql, pdo_pgsql or pdo_sqlite
 * (ConfigurationException 6020 otherwise).
 *
 * Thread-safety: immutable; safe to share. Each call opens a new session.
 *
 * Side effects: connects to the server; dispatches ConnectionEstablished
 * with the connection name, or ConnectionError when the connect fails,
 * when a PSR-14 dispatcher is given. The connection gets the same
 * dispatcher for its query and transaction events, and a cache scope of its
 * own, so connections to other databases or tenants never share cached rows;
 * two SQLite databases in memory are always other databases.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Core\Middleware\RetryMiddleware;
 * use KaririCode\Database\DsnParser;
 *
 * $factory = new ConnectionFactory([new RetryMiddleware()]);
 * $params = (new DsnParser())->parse('sqlite::memory:');
 *
 * $connection = $factory->createConnection($params, 'default');
 *
 * assert($connection->platform->version->isSqlite());
 * assert($connection->ping());
 * ```
 *
 * References: ADR-002 (middleware order); ADR-003 (version-aware
 * platforms); ADR-013 (events); SPEC-001 §2.3 and §4.
 *
 * @see https://www.php-fig.org/psr/psr-14/
 *
 * @api
 */
final class ConnectionFactory
{
    /** @param array<int, Middleware> $middlewares */
    public function __construct(
        private readonly array $middlewares = [],
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {}

    public function createConnection(ConnectionParams $params, string $name = 'default'): DefaultConnection
    {
        $driverType = $params->driverType();
        $driver = $this->applyMiddlewares($this->createDriver($driverType));
        $start = hrtime(true);

        try {
            $driverConnection = $driver->connect($params);
        } catch (DatabaseException $e) {
            $this->eventDispatcher?->dispatch(new ConnectionError(exception: $e));

            throw $e;
        }

        $this->eventDispatcher?->dispatch(new ConnectionEstablished(
            connectionName: $name,
            driverType: $driverType->value,
            durationMs: (hrtime(true) - $start) / 1_000_000,
        ));
        $platform = $this->detectPlatform($driverConnection, $driverType);

        return DefaultConnection::scoped(
            driverConnection: $driverConnection,
            platform: $platform,
            eventDispatcher: $this->eventDispatcher,
            cacheScope: $this->cacheScope($params),
        );
    }

    /** Two connections share cached rows only when they see the same data: same server, database, user, charset and tenant. */
    private function cacheScope(ConnectionParams $params): string
    {
        $scope = [$params->driver, $params->host, $params->port, $params->database, $params->username, $params->charset];

        if ($params->driver === DriverType::PdoSqlite->value && self::isInMemory($params->database)) {
            $scope[] = random_bytes(16); // a database of its own for each connection, whatever its name
        }

        foreach ($this->middlewares as $middleware) {
            if ($middleware instanceof TenancyMiddleware) {
                $scope[] = $middleware->schema();
            }
        }

        return serialize($scope);
    }

    /** The names that SQLite and PdoSqliteDriver read as memory. */
    private static function isInMemory(string $database): bool
    {
        return in_array($database, ['', '0', ':memory:'], true) || preg_match('/\Afile:(?::memory:|.*[?&](?:mode=memory|vfs=memdb))/s', $database) === 1;
    }

    private function createDriver(DriverType $type): Driver
    {
        return match ($type) {
            DriverType::PdoMysql => new PdoMySqlDriver(),
            DriverType::PdoPgsql => new PdoPgSqlDriver(),
            DriverType::PdoSqlite => new PdoSqliteDriver(),
        };
    }

    private function applyMiddlewares(Driver $driver): Driver
    {
        foreach (array_reverse($this->middlewares) as $middleware) {
            $driver = $middleware->wrap($driver);
        }

        return $driver;
    }

    private function detectPlatform(DriverConnection $conn, DriverType $driverType): Platform
    {
        $version = $this->detectVersion($conn, $driverType);

        return match ($driverType) {
            DriverType::PdoMysql => new MySqlPlatform($version),
            DriverType::PdoPgsql => new PostgreSqlPlatform($version),
            DriverType::PdoSqlite => new SqlitePlatform($version),
        };
    }

    private function detectVersion(DriverConnection $conn, DriverType $driverType): PlatformVersion
    {
        $native = $conn->nativeConnection();

        if (!$native instanceof \PDO) {
            return new PlatformVersion('unknown', 0);
        }

        $versionString = ScalarValue::asString($native->getAttribute(\PDO::ATTR_SERVER_VERSION), 'version');

        return match ($driverType) {
            DriverType::PdoMysql => $this->parseMySqlVersion($versionString),
            DriverType::PdoPgsql => $this->parsePostgreSqlVersion($versionString),
            DriverType::PdoSqlite => $this->parseSqliteVersion($versionString),
        };
    }

    private function parseMySqlVersion(string $version): PlatformVersion
    {
        $isMariaDb = stripos($version, 'mariadb') !== false;
        $vendor = $isMariaDb ? 'mariadb' : 'mysql';

        if (preg_match('/(\d+)\.(\d+)\.(\d+)/', $version, $m)) {
            return new PlatformVersion(vendor: $vendor, major: (int) $m[1], minor: (int) $m[2], patch: (int) $m[3]);
        }

        return new PlatformVersion($vendor, 0);
    }

    private function parsePostgreSqlVersion(string $version): PlatformVersion
    {
        if (preg_match('/(\d+)\.?(\d*)/', $version, $m)) {
            return new PlatformVersion(vendor: 'postgresql', major: (int) $m[1], minor: (int) $m[2]);
        }

        return new PlatformVersion('postgresql', 0);
    }

    private function parseSqliteVersion(string $version): PlatformVersion
    {
        if (preg_match('/(\d+)\.(\d+)\.(\d+)/', $version, $m)) {
            return new PlatformVersion(vendor: 'sqlite', major: (int) $m[1], minor: (int) $m[2], patch: (int) $m[3]);
        }

        return new PlatformVersion('sqlite', 0);
    }
}
