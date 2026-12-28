# KaririCode Database

[![CI](https://github.com/KaririCode-PHP/database/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/database/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/kariricode/database)](https://packagist.org/packages/kariricode/database)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20level%201-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20level%202-blue)](SECURITY.md)
[![Spec](https://img.shields.io/badge/Spec-4.8.1-blue)](https://github.com/KaririCode-PHP/specification/releases/tag/v4.8.1)

Driver-agnostic SQL connections with read/write splitting, transactions, a middleware pipeline and a query builder.

A database abstraction layer (DBAL) with platform dialects, an extensible type
system and read-only schema introspection.

## Contents

- [Overview](#overview)
- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Connection management](#connection-management)
- [Read/Write splitting](#readwrite-splitting)
- [Transactions](#transactions)
- [Middleware pipeline](#middleware-pipeline)
- [Query builder](#query-builder)
- [PSR integration](#psr-integration)
- [Platform support](#platform-support)
- [Limits](#limits)
- [Architecture](#architecture)
- [Ecosystem](#ecosystem)
- [Errors](#errors)
- [Conformance](#conformance)
- [Compatibility](#compatibility)
- [Development](#development)
- [Documentation](#documentation)
- [Security](#security)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

## Overview

Three KaririCode packages (ORM, DataFlow, Tenancy) independently reimplemented PDO wrappers, connection management, and transaction handling. `kariricode/database` consolidates this into a single, well-tested DBAL foundation that all three depend on — eliminating duplication, enabling shared middleware (logging, profiling, tenancy), and providing semantic exception conversion across all database operations.

## Requirements

Requires PHP 8.4+ and at least one database extension:

```bash
# MySQL/MariaDB (most common)
ext-pdo_mysql

# PostgreSQL
ext-pdo_pgsql

# SQLite
ext-pdo_sqlite
```

## Installation

```bash
composer require kariricode/database
```

## Usage

```php
// illustrative — needs a database or network connection
use KaririCode\Database\Core\Connection\ConnectionRegistry;
use KaririCode\Database\ValueObject\ConnectionParams;

// Configure connections
$manager = new ConnectionRegistry([
    'default' => new ConnectionParams(
        driver: 'pdo_mysql',
        host: 'localhost',
        port: 3306,
        database: 'myapp',
        username: 'myapp',                          // its own account, with the grants it needs
        password: (string) getenv('DB_PASSWORD'),
        charset: 'utf8mb4',
    ),
]);

// Get connection (lazy — connects on first use)
$conn = $manager->defaultConnection();

// Query
$result = $conn->executeQuery(
    'SELECT * FROM users WHERE status = ?',
    ['active'],
);

foreach ($result->fetchAllAssociative() as $row) {
    echo $row['name'] . "\n";
}

// Transactional write
$conn->transactional(function ($conn) {
    $conn->executeStatement(
        'INSERT INTO users (name, email) VALUES (?, ?)',
        ['Walmir', 'walmir@kariricode.org'],
    );
});
```

## Connection management

Named connections with lazy initialization, from `ConnectionParams` or a DSN:

```php
// illustrative — a fragment of a larger file
use KaririCode\Database\Core\Connection\ConnectionRegistry;
use KaririCode\Database\ValueObject\ConnectionParams;

$manager = new ConnectionRegistry([
    'primary' => new ConnectionParams(driver: 'pdo_pgsql', ...),
    'analytics' => 'mysql://app:pw@analytics:3306/events?charset=utf8mb4',
    'cache' => 'sqlite:////var/lib/app/cache.db',   // absolute; sqlite:///cache.db is relative
]);

$primary = $manager->get('primary');
$analytics = $manager->get('analytics');
```

With a PSR-14 dispatcher on the factory, each connect is reported as `ConnectionEstablished` (with the registry name) or `ConnectionError`.

### Encrypted connections

Name the authority that signed the server's certificate for every server that is not on the same machine:

```php
// illustrative — needs a server with a certificate
use KaririCode\Database\Core\Connection\ConnectionRegistry;
use KaririCode\Database\ValueObject\ConnectionParams;

$manager = new ConnectionRegistry([
    'primary' => new ConnectionParams(driver: 'pdo_pgsql', host: 'db.internal', ..., tlsCaFile: '/etc/ssl/db-ca.pem'),
    'analytics' => 'mysql://app:pw@analytics.internal/events?tls_ca_file=/etc/ssl/db-ca.pem',
]);
```

The session then runs over TLS, with a server whose certificate that authority signed for the configured host, or it does not open: a server without TLS, another authority and another host name are refused (6010). A public authority is in the bundle of the system, such as `/etc/ssl/certs/ca-certificates.crt`.

Without `tlsCaFile` the PHP driver decides, and it does not check the server: `pdo_mysql` connects in plain text, and `pdo_pgsql` uses TLS when the server offers it. A PostgreSQL DSN also takes the TLS parameters of libpq (`sslmode`, `sslrootcert`, `sslcert`, `channel_binding` and the rest, except `sslpassword`, which a stack trace would show). A request for TLS that the driver cannot apply, such as `sslmode` in a MySQL DSN or `tlsCaFile` for a Unix socket of PostgreSQL, is refused before it connects (6021); it is never dropped ([ADR-018](docs/adr/ADR-018-verified-tls.md)).

## Read/Write splitting

Transparent routing to read replicas:

```php
// illustrative — $manager comes from your application or an earlier example
use KaririCode\Database\Core\Connection\ReadWriteConnection;

$conn = new ReadWriteConnection(
    write: $manager->get('primary'),
    reads: [$manager->get('replica1'), $manager->get('replica2')],
    sticky: true,
);

// Routed to random replica
$conn->executeQuery('SELECT * FROM users');

// Routed to primary
$conn->executeStatement('UPDATE users SET ...');

// Sticky: all subsequent reads go to primary
$conn->executeQuery('SELECT * FROM users WHERE id = ?', [1]);
```

## Transactions

Savepoint-based nesting:

```php
// illustrative — $conn comes from your application or an earlier example
$conn->beginTransaction();              // BEGIN
    $conn->executeStatement('INSERT ...');
    $conn->beginTransaction();          // SAVEPOINT kariricode_sp_2
        $conn->executeStatement('INSERT ...');
        $conn->rollBack();              // ROLLBACK TO SAVEPOINT kariricode_sp_2
    // Inner work undone, outer still active
$conn->commit();                        // COMMIT
```

## Middleware pipeline

Decorate drivers with cross-cutting concerns:

```php
// illustrative — $psrLogger comes from your application or an earlier example
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\Core\Middleware\LoggingMiddleware;
use KaririCode\Database\Core\Middleware\RetryMiddleware;
use KaririCode\Database\Core\Middleware\TenancyMiddleware;
use KaririCode\Database\Core\Resilience\TransientFailureRetryPolicy;

// Outermost first (ADR-002): Logging, Profiling, Retry, Tenancy.
$factory = new ConnectionFactory([
    new LoggingMiddleware($psrLogger),
    new RetryMiddleware(new TransientFailureRetryPolicy(maxAttempts: 3)),
    new TenancyMiddleware(static fn(): ?string => $tenant->schema()),
]);
```

`RetryMiddleware` retries only the connect, never a statement, so a retry cannot repeat a write.

`TenancyMiddleware` points a session at the schema (PostgreSQL) or database (MySQL) of the tenant it opens for. Open a connection for each tenant: a session that moves to another tenant later keeps the cache scope of the first, so give each tenant its own store or `CacheProfile` key there ([ADR-010](docs/adr/ADR-010-result-cache.md)). The switch is routing, not authorization: what a tenant's database user may reach is decided by its grants on the server.

## Query builder

Entity-agnostic, dialect-aware SQL query builder (ref: Doctrine DBAL 4.4 — QueryBuilder is in DBAL, not ORM):

```php
// illustrative — $conn comes from your application or an earlier example
$qb = $conn->createQueryBuilder();
$result = $qb
    ->select('u.id', 'u.name', 'u.email')
    ->from('users', 'u')
    ->innerJoin('u', 'profiles', 'p', 'u.id = p.user_id')
    ->where('u.status = ?')
    ->orderBy('u.name', 'ASC')
    ->setMaxResults(20)
    ->setParameter(0, 'active')
    ->executeQuery();

// One row at a time; the driver still keeps the whole result (SECURITY.md)
foreach ($result->iterateAssociative() as $row) {
    process($row);
}
```

The ORM extends this builder with entity-aware features (hydration, relations). DataFlow uses it directly for ETL queries.

## PSR integration

| Concern | Port | Where |
|---|---|---|
| Events | PSR-14 `EventDispatcherInterface` | `new ConnectionFactory($middlewares, $dispatcher)` |
| Result cache | PSR-16 `CacheInterface` | `new CacheProfile(ttl: 60, cache: $cache)` — the default key holds the server, database, user and tenant of the connection; `resultCacheKey()` of the `DefaultConnection` gives it, to delete an entry after a write |
| Connection and query log | PSR-3 `LoggerInterface` | `new LoggingMiddleware($logger)` — logs each connect, a failed one at error level, and SQL with the parameter count, never values |
| Retry | `Contract\Resilience\RetryPolicy` | `new RetryMiddleware(new TransientFailureRetryPolicy())` |

## Platform support

| Database       | Driver          | Platform            |
|----------------|-----------------|---------------------|
| MySQL 5.7+     | `pdo_mysql`     | `MySqlPlatform`     |
| MariaDB 10.4+  | `pdo_mysql`     | `MySqlPlatform`     |
| PostgreSQL 12+ | `pdo_pgsql`     | `PostgreSqlPlatform`|
| SQLite 3.8+    | `pdo_sqlite`    | `SqlitePlatform`    |

CI runs the server suites (`tests/Integration/Server`) against PostgreSQL 16 and MariaDB 10.11, and the rest of the suite on SQLite; the older versions above are what the platforms detect, not what CI runs. To run the server suites locally, point the environment at your servers:

```bash
export KARIRICODE_DATABASE_PGSQL_URL='pgsql://user:pw@127.0.0.1:5432/test'
export KARIRICODE_DATABASE_MYSQL_URL='mysql://user:pw@127.0.0.1:3306/test'
eval "$(tools/ci/tls-servers.sh start)"   # TlsServerTest: servers with a certificate, in Docker
composer test
tools/ci/tls-servers.sh stop
```

Without them those tests are skipped.

## Limits

- A nested transaction needs savepoints: on a platform without them, a nested `beginTransaction()` throws instead of becoming a no-op ([ADR-005](docs/adr/ADR-005-savepoint-based-nested-transactions.md)).
- The schema inspector reads the schema; it does not change it ([ADR-008](docs/adr/ADR-008-schema-inspector-read-only.md)).
- `ReadWriteConnection` takes the primary's platform: replicas of another platform are not supported ([ADR-014](docs/adr/ADR-014-spec-naming.md)).

## Architecture

| Layer      | Files | Purpose                                   |
|------------|------:|-------------------------------------------|
| Contract   | 12    | Interfaces (promoted to kariricode/contract in Phase 2) |
| Driver     | 11    | PDO drivers, TLS options, wrappers and exception converters |
| Core\Connection | 6     | Transactions, savepoints, advisory locks, events; registry, factory, read/write routing |
| Cache      | 2     | Result cache profile and cached result    |
| Query      | 3     | Entity-agnostic SQL query builder         |
| Core\Middleware | 4     | Decoration: logging, profiling, tenancy, retry |
| Platform   | 3     | SQL dialect abstraction                   |
| Type       | 21    | PHP↔DB type conversion registry           |
| Schema     | 3     | Read-only metadata introspection          |
| ValueObject| 8     | Immutable configuration and metadata objects |
| Enum       | 7     | Driver, parameter, column and isolation types |
| Event      | 6     | PSR-14 connection, query and transaction events |
| Exception  | 9     | Semantic exception hierarchy with factories |
| Resilience, DSN | 2 | Retry policy; DATABASE_URL parser     |
| **Total**  | **97** |                                          |

## Ecosystem

`kariricode/database` is the DBAL foundation layer:

```
kariricode/contract  ←  kariricode/database
                            ↑        ↑        ↑
                      kariricode/  dataflow  tenancy
                          orm
```

It replaces duplicated PDO wrappers in ORM, DataFlow, and Tenancy with a single, tested implementation featuring middleware support, semantic exceptions, and platform-aware type conversion.

## Errors

Every exception implements `KaririCode\Database\Exception\DatabaseException` and the `kariricode/contract` family that says who can fix it (KaririCode Specification 4.8.1 §8.4), so an edge maps it without knowing this package:

| Family | Classes | HTTP |
|---|---|---|
| `Runtime` | `ConnectionException`, `TransactionException`, `QueryException`, `TypeConversionException` | 503 or 500 |
| `Configuration` | `ConfigurationException`, `UnusableTlsOptionException`, `PlatformException`, `SchemaException` (and `NotFound`, its 5.0 family, until 6.0.0) | 500 |

The application's code or its migrations name a table and a column, so a missing one is a fault of the setup, and `Category::of()` of `kariricode/exception` reads `Configuration` first. `PlatformException::$feature`, `UnusableTlsOptionException::$option` and `TypeConversionException::$phpType` and `$dbType` are typed properties. Until 6.0.0 a class carries several codes, and `QueryException` and `TransactionException` mix misuses (6030, 6037, 6040, 6060) with faults of the server; 6.0.0 gives each failure a class and the family of who can fix it ([ADR-017](docs/adr/ADR-017-specification-4-8-1.md)).

Messages carry a `[DB_nnnn]` code and never echo SQL, driver text, DSNs or values; the driver error stays on `getPrevious()`, and `QueryException::$sqlState` exposes the SQLSTATE. Full map: SPEC §12.

Driver errors are converted where they happen (ADR-004): a duplicate key is `QueryException` 6032 on every vendor, wrong credentials are `ConfigurationException` 6012, an unreachable server is `ConnectionException` 6010. No `PDOException` reaches the caller.

## Conformance

The package manifest declares KaririCode Specification 4.8.1, ARFA 1.3 level 1 and ASVS 5.0 level 2, the minimum that Section 22 of the Specification asks of Database (`composer.json`, `extra.kariricode`). [QD-V480-COMPLIANCE](docs/quality/QD-V480-COMPLIANCE.md) records an earlier measured revision; it is not admission evidence for a new candidate. The current development target is [Specification 4.10.1](https://github.com/KaririCode-PHP/specification/tree/365d2b1a5f37f0fce8b7a4ce09591a8107ae6b1e); the Specification declaration is not advanced until the corresponding evidence is approved.

| Standard | Declared in `composer.json` |
|---|---|
| KaririCode Specification | 4.8.1 |
| ARFA | 1.3, level 1 |
| OWASP ASVS | 5.0, level 2 |
| Error codes | 6000–6199 |

The ASVS 5.0 requirements, one by one, with the tests behind them:
[SECURITY.md](SECURITY.md#asvs-50-requirement-map).

## Compatibility

The 74 public types tagged `@api` are covered: within a major version, a release does not remove or rename a type, a public method, a public property, a constant or an enum case, and does not change a signature in a way that breaks a caller (KaririCode Specification 4.6 §32.3). The 23 types tagged `@internal` are implementation: other packages do not use them, and they may change in any release. Message texts, performance and cache or serialized formats are not part of the promise.

## Development

The quality gates run through the [admitted KaririCode DevKit 1.14.0](https://github.com/KaririCode-PHP/devkit/releases/tag/v1.14.0), with
the configs committed at the root; the package has no `require-dev`,
Docker or Makefile. CI verifies the signed tag, exact source, PHAR and bundle
digests, and the attested official build before using the tool. The
mandatory `spec:check` runs after the independent development checks, so a
failure of it does not hide their evidence, and it fails the job if the
Specification is not met.

```bash
composer install     # the runtime dependencies, from composer.lock
kcode init           # the toolchain pinned in devkit.php, into .kcode/
composer check       # style, PHPStan, Psalm, complexity, the suites, mutation
composer security    # validate, audit of both locks, secret scan
composer perf-cachegrind  # instruction lanes of a query and of the builder (needs Valgrind)
composer sbom        # CycloneDX 1.5 to sbom.cdx.json
```

An application queries its database while it serves requests, so `composer
perf-cachegrind` keeps the speed of a query through the connection stack and of
the query builder: it counts the instructions of the lanes in
[tools/quality](tools/quality), with OPcache and with the JIT, and fails when
one grows more than 1% over the baseline committed in
`tools/quality/devkit-instructions.json` (KaririCode Specification 4.8.1 §13.4;
[ADR-017](docs/adr/ADR-017-specification-4-8-1.md)).

## Documentation

| Document | Description |
|----------|-------------|
| [SPEC-001](docs/spec/SPEC-001-database-abstraction-layer.md) | Full component specification |
| [ADR-001](docs/adr/ADR-001-two-layer-driver-connection.md) | Two-layer architecture |
| [ADR-002](docs/adr/ADR-002-middleware-decoration-pipeline.md) | Middleware pipeline |
| [ADR-003](docs/adr/ADR-003-platform-dialect-abstraction.md) | Platform dialects |
| [ADR-004](docs/adr/ADR-004-semantic-exception-conversion.md) | Exception conversion |
| [ADR-005](docs/adr/ADR-005-savepoint-based-nested-transactions.md) | Nested transactions |
| [ADR-006](docs/adr/ADR-006-read-write-connection-splitting.md) | Read/write splitting |
| [ADR-007](docs/adr/ADR-007-type-registry-extensible.md) | Type registry |
| [ADR-008](docs/adr/ADR-008-schema-inspector-read-only.md) | Schema inspector |
| [ADR-009](docs/adr/ADR-009-sql-query-builder-in-dbal.md) | SQL query builder in DBAL |
| [ADR-010](docs/adr/ADR-010-result-cache.md) | Result cache |
| [ADR-011](docs/adr/ADR-011-dsn-parser.md) | DSN parser |
| [ADR-012](docs/adr/ADR-012-bulk-insert.md) | Bulk insert |
| [ADR-013](docs/adr/ADR-013-connection-events.md) | Connection events |
| [ADR-014](docs/adr/ADR-014-spec-naming.md) | Spec naming |
| [ADR-015](docs/adr/ADR-015-spec-v433-migration.md) | Spec V4.3.3 migration |
| [ADR-016](docs/adr/ADR-016-toolchain-through-kcode.md) | Gates through KaririCode Devkit; mutation floor |
| [ADR-017](docs/adr/ADR-017-specification-4-8-1.md) | Specification 4.8.1: typed failure data, families, names, instruction lanes |
| [ADR-018](docs/adr/ADR-018-verified-tls.md) | Verified TLS to the server |
| [Competitive Analysis](docs/COMPETITIVE-ANALYSIS.md) | vs Doctrine DBAL, Laravel DB |
| [Critical Review](docs/CRITICAL-REVIEW.md) | 14 issues found and resolved |

## Security

Report a vulnerability privately, as [SECURITY.md](SECURITY.md) describes;
please do not open a public issue.
That policy also has the threat model, the ASVS 5.0 requirements with the test
behind each one, and what is left to the application and its deployment. Run the
rejection tests with `kcode test --group=fail-closed`; the server cases need the
servers of [Platform support](#platform-support).

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for the setup and the code rules.
Questions and bug reports go to
[GitHub issues](https://github.com/KaririCode-PHP/database/issues); pull
requests must pass `composer check`.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

[MIT](https://github.com/KaririCode-PHP/devkit/blob/main/LICENSE) © Walmir Silva / KaririCode Framework
