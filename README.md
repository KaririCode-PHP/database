# KaririCode Database

[![CI](https://github.com/KaririCode-PHP/database/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/database/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/kariricode/database)](https://packagist.org/packages/kariricode/database)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20level%201-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20level%202-blue)](SECURITY.md)
[![Spec](https://img.shields.io/badge/Spec-4.11.0-blue)](https://github.com/KaririCode-PHP/specification/releases/tag/v4.11.0)

Driver-agnostic SQL connections with read/write splitting, transactions, a middleware pipeline and a query builder.

PDO opens a session and runs a statement. What an application needs around that, it
writes itself: named connections, transactions that nest, one error for a duplicate key
on every database, reads sent to a replica. This library is that layer, for people
who want to write SQL. Use it for the order or billing tables of a service, for a
report or an export over many rows, for a SaaS that gives each customer its own
schema, or for a command-line tool that keeps its data in one SQLite file.

It works in any PHP 8.4 project, without a framework, on PostgreSQL, MySQL, MariaDB
or SQLite through PDO. SQLite in memory is enough to try it and to test with it; the
others need a running server.

## Contents

- [Overview](#overview)
- [Features](#features)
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
- [A type of your own](#a-type-of-your-own)
- [Limits](#limits)
- [Architecture](#architecture)
- [Ecosystem](#ecosystem)
- [Errors](#errors)
- [Conformance](#conformance)
- [Compatibility](#compatibility)
- [Upgrading from 5.x](#upgrading-from-5x)
- [Development](#development)
- [Documentation](#documentation)
- [Security](#security)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

## Overview

You write the SQL, or compose it with the query builder, and give the values apart.
Your code depends on one `Connection` interface; the driver, the dialect and the
vendor's error codes stay behind it. What every statement needs, such as a log or the
schema of a tenant, is added once, when the connection is built.

| You want to | Use | See |
|---|---|---|
| store an order and its stock change together, or neither | transactions that nest through savepoints | [Transactions](#transactions) |
| know that an e-mail is already taken, on any database | one code for each kind of failure | [Errors](#errors) |
| build a search with optional filters | the query builder | [Query builder](#query-builder) |
| import thousands of rows | bulk inserts, split by the limit of the database | [SPEC-001 §5.1](docs/spec/SPEC-001-database-abstraction-layer.md#51-bulk-insert) |
| send reads to replicas and still read your own writes | read/write splitting | [Read/Write splitting](#readwrite-splitting) |
| give each customer a schema or a database of its own | the tenancy middleware | [Middleware pipeline](#middleware-pipeline) |
| stop two workers from running the same job at once | advisory locks | [Transactions](#transactions) |
| find slow statements | the profiling middleware or the query events | [Middleware pipeline](#middleware-pipeline) |
| connect to a server over a network you do not trust | TLS with a verified certificate | [Encrypted connections](#encrypted-connections) |

**Before production**, decide two things: the database, with the table in
[Features](#features), and the authority that signs its certificate, in `tls_ca_file`.
Without that file the server is not verified, and MySQL and MariaDB connect in plain
text.

**Boundaries.** Rows come back as arrays: there is no mapping to objects, no
migrations and no connection pool. The application writes the SQL, decides who may
read or change a row, and deletes a cached result after a write. For entities and
migrations use [`kariricode/orm`](https://github.com/KaririCode-PHP/orm), which has
connections of its own; for documents, key-value data and search,
[`kariricode/nosql`](https://github.com/KaririCode-PHP/nosql).

## Features

**Which database.** The code you write against a connection stays the same; these
differences remain:

| | SQLite | PostgreSQL | MySQL and MariaDB |
|---|---|---|---|
| Driver, and scheme of the DSN | `pdo_sqlite`, `sqlite:` | `pdo_pgsql`, `pgsql:` | `pdo_mysql`, `mysql:` or `mariadb:` |
| Where the data is | a file, or memory | a server | a server |
| Without `tls_ca_file` | no network | TLS if the server offers it, not verified | plain text |
| Advisory locks | none | held until the transaction ends | held until released, or until the session ends |
| A tenant is | not supported | a schema | a database |
| Isolation levels | read uncommitted, serializable | the four of SQL | the four of SQL |
| `CREATE` or `ALTER` in a transaction | is part of it | is part of it | commits what came before it |
| `RETURNING` | from 3.35 | yes | MariaDB, from 10.5 |
| Common table expressions | from 3.8 | yes | MySQL 8.0, MariaDB 10.2 |
| Values bound in one statement | 32,766 (999 before 3.32) | 65,535 | 65,535 |

The connection can answer the last three at run time, with the vendor and version of
the server. It also writes the upsert (`ON CONFLICT` or `ON DUPLICATE KEY UPDATE`),
the quoted name and the boolean literal of its dialect.
[SPEC-001 §6](docs/spec/SPEC-001-database-abstraction-layer.md#6-platform-layer)

**Connecting**

- **Named connections.** Declared in one place, as parameters or as a `DATABASE_URL`,
  and opened on first use. A health check pings each one, for a readiness probe.
  [Connection management](#connection-management)
- **Verified TLS.** One option names the authority. The session is then encrypted, with
  the server you configured, or it does not open; a TLS option that a driver cannot
  apply is refused, never ignored. [Encrypted connections](#encrypted-connections)
- **Primary and replicas.** Reads go to a replica; statements, transactions and locks go
  to the primary. After a write, reads stay there too, unless you turn that off.
  [Read/Write splitting](#readwrite-splitting)

**Querying**

- **Statements and rows.** Values are bound by native prepared statements. Rows come back
  as associative, numeric, single-column, key-value or indexed arrays, all at once or
  one at a time; a row reader gives typed values and refuses a missing column. `insert()`,
  `update()` and `delete()` take arrays.
  [SPEC-001 §2.1](docs/spec/SPEC-001-database-abstraction-layer.md#21-contracts-13-interfaces)
- **Query builder.** Joins, grouping, unions, common table expressions (recursive too),
  paging, nested conditions and bulk inserts. [Query builder](#query-builder)
- **Result cache.** Any PSR-16 store, for the time you give each query. An entry stays with
  the database, user and tenant that the connection opened for, unless you name its key
  yourself; you delete it after a write.
  [SPEC-001 §4.1](docs/spec/SPEC-001-database-abstraction-layer.md#41-result-cache)
- **Types.** 18 converters between PHP and column values, among them dates, decimals and
  large integers as text, JSON and binary. You call them, and can add your own; a value
  that does not fit is refused. [SPEC-001 §2.4](docs/spec/SPEC-001-database-abstraction-layer.md#24-enums-and-types)
- **Schema inspection.** Tables, columns, indexes and foreign keys of a live database, one
  inspector for each kind of database. It reads and never changes the schema.
  [ADR-008](docs/adr/ADR-008-schema-inspector-read-only.md)

**Concurrency**

- **Transactions.** A callback is committed whole or not at all, and a transaction inside
  another is a savepoint. When the server ends a transaction by itself, as after a
  deadlock on MySQL, nothing more runs until your code has ended it too.
  [Transactions](#transactions)
- **Isolation.** Set the level for the next transactions of the session.
  [SPEC-001 §4.2](docs/spec/SPEC-001-database-abstraction-layer.md#42-transaction-isolation)
- **Advisory locks.** Wait for a lock named by a number, or try it without waiting.
  [Transactions](#transactions)

**Operating**

- **Middleware.** Logging through PSR-3, profiling with a callback for slow statements,
  retry of a failed connect, and a schema or database for each tenant. You can add your
  own. [Middleware pipeline](#middleware-pipeline)
- **Events.** Through PSR-14: a connection opened or failed, a statement run or failed, a
  transaction begun, committed or rolled back. They carry the bound values, so redact them
  before you log. [SPEC-001 §2.3](docs/spec/SPEC-001-database-abstraction-layer.md#23-events)
- **Failures.** Coded exceptions, whose messages hold no SQL, value or credential. A duplicate
  key, a foreign key and a missing value have one code on every database. A retry policy tells a deadlock or a lost server from an error that a new
  attempt does not fix. [Errors](#errors)
- **Your own parts.** Middleware, type converters and the retry policy plug in. A driver or a
  dialect of your own goes to the constructor of the connection; the registry and the
  factory build the three above only. [ADR-001](docs/adr/ADR-001-two-layer-driver-connection.md)

## Requirements

- PHP ^8.4 with `ext-pdo`
- [kariricode/contract](https://github.com/KaririCode-PHP/contract) ^3.0, and the interfaces
  of PSR-3 (`psr/log`), PSR-14 (`psr/event-dispatcher`) and PSR-16 (`psr/simple-cache`), which
  Composer installs
- The PDO driver of your database:

| Database | Extension |
|---|---|
| SQLite | `ext-pdo_sqlite` |
| PostgreSQL | `ext-pdo_pgsql` |
| MySQL, MariaDB | `ext-pdo_mysql` |

A logger, an event dispatcher and a cache are optional, and any implementation of the PSR
works.

## Installation

```bash
composer require kariricode/database
```

## Usage

This file needs `pdo_sqlite` and no server. It moves money between two accounts, and then
tries a transfer that the database refuses:

```php
<?php

declare(strict_types=1);

require 'vendor/autoload.php';

use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Connection\ConnectionRegistry;
use KaririCode\Database\Enum\ParameterType;
use KaririCode\Database\Exception\ConstraintViolationException;

$registry = new ConnectionRegistry(['default' => 'sqlite:///:memory:']);
$connection = $registry->defaultConnection();   // the connection opens here

$connection->executeStatement(
    'CREATE TABLE accounts (owner VARCHAR(40) PRIMARY KEY, balance INTEGER NOT NULL CHECK (balance >= 0))',
);
$connection->createQueryBuilder()
    ->insert('accounts')
    ->bulkValues([['owner' => 'Ana', 'balance' => 100], ['owner' => 'Davi', 'balance' => 50]])
    ->executeStatement();

// Both updates are stored, or neither.
$transfer = static fn(int $amount): mixed => $connection->transactional(
    static function (Connection $c) use ($amount): void {
        $c->executeStatement('UPDATE accounts SET balance = balance + ? WHERE owner = ?', [$amount, 'Davi']);
        $c->executeStatement('UPDATE accounts SET balance = balance - ? WHERE owner = ?', [$amount, 'Ana']);
    },
);

$transfer(30);

try {
    $transfer(500);                             // Ana does not have it: the second update is refused
} catch (ConstraintViolationException) {
    // Davi's update is undone: nothing of this transfer is stored
}

$query = $connection->createQueryBuilder();
$balances = $query
    ->select('owner', 'balance')
    ->from('accounts')
    ->where('balance > ' . $query->createNamedParameter(0, ParameterType::INTEGER->value))
    ->orderBy('owner')
    ->executeQuery()
    ->fetchAllKeyValue();

assert($balances === ['Ana' => 70, 'Davi' => 80]);
print_r($balances);
```

It prints the balances 70 and 80: the refused transfer left nothing behind.

### Connect to a server

The rest of the code stays the same; only the connection changes:

```php
// illustrative: needs a PostgreSQL server with a certificate
use KaririCode\Database\Core\Connection\ConnectionRegistry;
use KaririCode\Database\ValueObject\ConnectionParams;

$registry = new ConnectionRegistry([
    'default' => new ConnectionParams(
        driver: 'pdo_pgsql',                        // or pdo_mysql
        host: 'db.internal',
        port: 5432,                                 // the default is 3306, for any driver
        database: 'shop',
        username: 'shop',                           // its own account, with the grants it needs
        password: (string) getenv('DB_PASSWORD'),
        tlsCaFile: '/etc/ssl/db-ca.pem',            // the server is verified, or nothing opens
    ),
]);
```

The same in one variable is
`DATABASE_URL=pgsql://shop:pw@db.internal/shop?tls_ca_file=/etc/ssl/db-ca.pem`, given to
the registry as text; a DSN without a port uses the one of its database. Percent-encode `@`,
`:`, `/`, `?`, `#`, `%` and `+` in the user name and the password: a raw `+` is read as a space.

## Connection management

Named connections with lazy initialization, from `ConnectionParams` or a DSN:

```php
// illustrative: a fragment that needs both servers
use KaririCode\Database\Core\Connection\ConnectionRegistry;
use KaririCode\Database\ValueObject\ConnectionParams;

$manager = new ConnectionRegistry([
    'primary' => new ConnectionParams(driver: 'pdo_pgsql', port: 5432, ...),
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
    'primary' => new ConnectionParams(driver: 'pdo_pgsql', host: 'db.internal', port: 5432, ..., tlsCaFile: '/etc/ssl/db-ca.pem'),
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

// Routed to a replica, picked at random on the first read and kept
$conn->executeQuery('SELECT * FROM users');

// Routed to primary
$conn->executeStatement('UPDATE users SET ...');

// Sticky: all subsequent reads go to primary
$conn->executeQuery('SELECT * FROM users WHERE id = ?', [1]);
```

The method decides the route, not the SQL: `executeQuery()` sends an `INSERT … RETURNING` or a `SELECT … FOR UPDATE` to a replica too. Run those in a transaction, or call `ensureConnectedToPrimary()` first. The query builder of this connection always runs on the primary, and its `executeStatement()` is a write like any other. A decorator of your own around the primary implements `PrimaryConnection`, so that this also holds for its builder and for a transaction that the server ended. In a worker that keeps the object between requests, `ensureConnectedToReplica()` ends the sticky mode of the last one ([ADR-006](docs/adr/ADR-006-read-write-connection-splitting.md)).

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

`transactional()` does the same around a callback, as in [Usage](#usage): it commits what the callback wrote, or stores nothing of it and throws the first failure. Catch a failure outside the callback, not inside it: on PostgreSQL a failed statement undoes the transaction, and on MySQL a deadlock ends it. A part that may fail goes in a `transactional()` of its own. Leave the end of the transaction to it too. After a `commit()` or `rollBack()` of its own, a callback has no transaction: each statement is refused with `NoActiveTransactionException` (6060) until it begins another one, and so is the end of the callback when none is open. A callback that works in batches calls `transactional()` for each of them ([ADR-005](docs/adr/ADR-005-savepoint-based-nested-transactions.md)).

An advisory lock keeps two processes from doing the same work at the same time. Its name is a number that you choose:

```php
// illustrative: needs a PostgreSQL, MySQL or MariaDB server; $conn comes from your application
use KaririCode\Database\Contract\Connection;

$conn->transactional(static function (Connection $c): void {
    if (!$c->tryAdvisoryLock(42)) {
        return;                         // another process is closing the day
    }

    $c->executeStatement('INSERT INTO closings (day) VALUES (CURRENT_DATE)');
});
$conn->releaseAdvisoryLock(42);         // MySQL and MariaDB; PostgreSQL released it with the transaction
```

`advisoryLock()` waits until the lock is free.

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

`RetryMiddleware` retries only the connect, never a statement, so a retry cannot repeat a write. After a deadlock, repeat the whole `transactional()` in your code; the same policy says whether to try again and how long to wait. It says yes after a lost session (6011) too: open a new connection first, and if `commit()` was the call that failed, check whether the server stored the transaction before the session ended.

`ProfilingMiddleware` keeps each statement that ran in memory with its duration, and calls you back for one slower than a threshold. Leave it out of production, or call `reset()` between requests. A statement that fails leaves neither a profile nor a log record: log its exception, or listen to `ConnectionError`. For a middleware of your own, implement `Contract\Middleware`.

`TenancyMiddleware` points a session at the schema (PostgreSQL) or database (MySQL) of the tenant it opens for. Open a connection for each tenant: a session that moves to another tenant later keeps the cache scope of the first, so give each tenant its own store or `CacheProfile` key there ([ADR-010](docs/adr/ADR-010-result-cache.md)). A name that the server would take for another one is refused before the connect (`DatabaseNotFoundException`, 6013): on PostgreSQL one of more than 63 bytes, or `$user`; on MySQL and MariaDB one with a character beyond U+FFFF, such as an emoji ([SPEC-001 §3.3](docs/spec/SPEC-001-database-abstraction-layer.md#33-names-that-choose-the-data)). With persistent sessions (`PDO::ATTR_PERSISTENT`) each tenant has a pool of its own, so each PHP process keeps one session for each tenant that it served: count them against the connection limit of the server ([ADR-002](docs/adr/ADR-002-middleware-decoration-pipeline.md)). The switch is routing, not authorization: what a tenant's database user may reach is decided by its grants on the server.

## Query builder

It composes `SELECT`, `INSERT`, `UPDATE` and `DELETE`, and knows tables and columns, not entities ([ADR-009](docs/adr/ADR-009-sql-query-builder-in-dbal.md)):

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

Names, conditions, sort directions and the second argument of `set()` are SQL: write them in code, and pass a value through `setParameter()`, `createNamedParameter()`, `values()` or `bulkValues()`. `ExpressionBuilder` writes comparisons and groups them with AND and OR.

Each condition applies as a whole: in `where('tenant = ?')->andWhere('a = 1 OR b = 1')` the tenant limits both. The calls are written in their order, and SQL reads `AND` before `OR`, so `where('a')->orWhere('b')->andWhere('c')` means `a OR (b AND c)`. For the other meaning put both in one condition: `where('a OR b')->andWhere('c')` ([SPEC-001 §5.3](docs/spec/SPEC-001-database-abstraction-layer.md#53-conditions)).

To turn the filters of a REST request into conditions, use [`kariricode/query-filter`](https://github.com/KaririCode-PHP/query-filter), which compiles them onto this builder.

## PSR integration

| Concern | Port | Where |
|---|---|---|
| Events | PSR-14 `EventDispatcherInterface` | `new ConnectionFactory($middlewares, $dispatcher)` |
| Result cache | PSR-16 `CacheInterface` | `new CacheProfile(ttl: 60, cache: $cache)` — the default key holds the server, database, user and tenant of the connection; `resultCacheKey()` of the `DefaultConnection` gives it, to delete an entry after a write |
| Connection and query log | PSR-3 `LoggerInterface` | `new LoggingMiddleware($logger)` — logs each connect, a failed one at error level, and each statement that ran with its parameter count, never values |
| Retry | `Contract\Resilience\RetryPolicy` | `new RetryMiddleware(new TransientFailureRetryPolicy())` |

## Platform support

| Database       | Driver          | Platform            |
|----------------|-----------------|---------------------|
| MySQL 5.7+     | `pdo_mysql`     | `MySqlPlatform`     |
| MariaDB 10.4+  | `pdo_mysql`     | `MySqlPlatform`     |
| PostgreSQL 12+ | `pdo_pgsql`     | `PostgreSqlPlatform`|
| SQLite 3.8+    | `pdo_sqlite`    | `SqlitePlatform`    |

The differences between them are in [Features](#features). On SQLite, the upsert needs 3.24.

CI runs the server suites (`tests/Integration/Server`, except `TlsServerTest`, which needs servers with a certificate) against PostgreSQL 16, MySQL 8.4, and MariaDB 10.11 and 11.8, and the rest of the suite on SQLite; the older versions above are what the platforms detect, not what CI runs. To run the server suites locally, point the environment at your servers:

```bash
export KARIRICODE_DATABASE_PGSQL_URL='pgsql://user:pw@127.0.0.1:5432/test'
export KARIRICODE_DATABASE_MYSQL_URL='mysql://user:pw@127.0.0.1:3306/test'
eval "$(tools/ci/tls-servers.sh start)"   # TlsServerTest: servers with a certificate, in Docker
composer test
tools/ci/tls-servers.sh stop
```

Without them those tests are skipped.

## A type of your own

A text column may hold dates in the format of another program. Register a type that names the format, and read the column with it:

```php
use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Contract\TypeConverter;
use KaririCode\Database\Core\Platform\SqlitePlatform;
use KaririCode\Database\Core\Type\TypeRegistry;
use KaririCode\Database\Exception\UnreadableValueException;
use KaririCode\Database\ValueObject\PlatformVersion;

$brazilianDate = new class implements TypeConverter {
    public function convertToDatabaseValue(mixed $value, Platform $platform): ?string
    {
        return $value instanceof DateTimeInterface ? $value->format('d/m/Y') : null;
    }

    public function convertToPhpValue(mixed $value, Platform $platform): ?DateTimeImmutable
    {
        $date = is_string($value) ? DateTimeImmutable::createFromFormat('!d/m/Y', $value) : null;

        // A day that does not exist is only a warning to PHP.
        return $date === false || DateTimeImmutable::getLastErrors() !== false
            ? throw UnreadableValueException::forType(phpType: get_debug_type($value), dbType: 'brazilian_date')
            : $date;
    }

    public function getSqlDeclaration(array $column, Platform $platform): string
    {
        return 'CHAR(10)';
    }
};

$types = new TypeRegistry();
$types->register('brazilian_date', $brazilianDate);

$day = $types->get('brazilian_date')->convertToPhpValue('01/02/2026', new SqlitePlatform(new PlatformVersion('sqlite', 3)));

assert($day->format('Y-m-d') === '2026-02-01');
```

## Limits

**Security**

- Without `tlsCaFile` nobody checks the server, and MySQL and MariaDB connect in plain text ([ADR-018](docs/adr/ADR-018-verified-tls.md)).
- Only values are bound. SQL text, table and column names, the keys of the arrays given to `insert()`, `update()` and `delete()`, and sort directions are written as they are: never take them from a request ([threat model](SECURITY.md#threat-model)).
- A tenant's schema is routing, not permission; the grants on the server decide ([Middleware pipeline](#middleware-pipeline)).

**Connections**

- There is no pool, other than the persistent sessions of PDO (`driverOptions`), and a lost session does not reconnect. In a long-running worker, call `disconnect()` on the registry and ask for the connection again; until then the health check reports it as down.
- PDO shares a persistent session between the connections of one process that have the same parameters and tenant, and with it the transaction: open one of them, not two ([ADR-002](docs/adr/ADR-002-middleware-decoration-pipeline.md)).
- `ReadWriteConnection` takes connections, not configurations: asking the registry for each replica opens them all. When the chosen replica fails, the read fails; no other one is tried ([ADR-006](docs/adr/ADR-006-read-write-connection-splitting.md)).
- It takes the primary's platform: replicas of another platform are not supported ([ADR-014](docs/adr/ADR-014-spec-naming.md)).
- A DSN option such as `connect_timeout` is not read by any driver. Use the PDO attributes of `driverOptions` ([SPEC-001 §7](docs/spec/SPEC-001-database-abstraction-layer.md#7-dsn-parser)).

**Transactions and locks**

- On MySQL and MariaDB, `CREATE`, `ALTER` and other DDL commit the open transaction, and nothing can undo that ([ADR-005](docs/adr/ADR-005-savepoint-based-nested-transactions.md)).
- A nested transaction needs savepoints: on a platform without them, a nested `beginTransaction()` throws instead of becoming a no-op ([ADR-005](docs/adr/ADR-005-savepoint-based-nested-transactions.md)).
- Two failures stay hidden, because PDO drops them: one that undoes a single statement later in a procedure of MySQL or MariaDB, so let it return its rows last; and an error among rows that you did not read on PostgreSQL with `PDO::ATTR_PREFETCH` set to 0 (PHP 8.5), after which `commit()` reports success although nothing is stored: read each result to its end there ([ADR-005](docs/adr/ADR-005-savepoint-based-nested-transactions.md)).
- `transactionIsolation()` returns the level set through this connection, and read committed before that, whatever the default of the server. Set the level outside a transaction: on PostgreSQL a rollback undoes it, and `transactionIsolation()` does not show that.
- On PostgreSQL an advisory lock taken outside a transaction is gone when the call returns. On MySQL and MariaDB its number is shared by the whole server ([What costs time or memory](SECURITY.md#what-costs-time-or-memory)).

**Queries and results**

- Rows hold what the driver returns; the type converters run only when you call them. `date`, `datetime`, `datetimetz` and `time` read the spelling of the databases and refuse any other (6120); for a column with a format of its own, [register a type](#a-type-of-your-own) ([ADR-007](docs/adr/ADR-007-type-registry-extensible.md)).
- An associative row has one value for each column name, so give two columns with the same name an alias each, or read them with `fetchNumeric()` ([SPEC-001 §2.2](docs/spec/SPEC-001-database-abstraction-layer.md#22-types-without-a-contract)).
- A value without a type is bound as text, so `false` becomes an empty string. Give `ParameterType::BOOLEAN->value` in the types ([SPEC-001 §2.4](docs/spec/SPEC-001-database-abstraction-layer.md#24-enums-and-types)).
- A float is sent with all its digits, so `0.1 + 0.2` is `0.30000000000000004` and equals no `DECIMAL` of 0.30. Give an amount as text, or round it first ([SPEC-001 §2.4](docs/spec/SPEC-001-database-abstraction-layer.md#24-enums-and-types)).
- Reading one row at a time saves PHP arrays, not the driver's memory: it still keeps the whole result ([What costs time or memory](SECURITY.md#what-costs-time-or-memory)).
- `setFirstResult()` has no effect without `setMaxResults()`. Both refuse a negative number (6040), and `setMaxResults(null)` removes the limit.
- An alias in `delete()` of the query builder needs MySQL 8.0.16 or MariaDB 11.6. An older server has none in a `DELETE` of one table and refuses the statement.
- `with()`, `union()` and `addUnion()` take the parameters of another builder along, under new names (`:dcInner1`). A builder that has positional parameters of its own cannot take them (6037): PDO reads one kind in a statement ([ADR-009](docs/adr/ADR-009-sql-query-builder-in-dbal.md)).
- A bulk insert may be several statements: run it in a transaction, or those before a failed one stay. It quotes the table as one name, so `schema.table` does not work there ([ADR-012](docs/adr/ADR-012-bulk-insert.md)).
- A write does not clear the result cache: delete the entry after the commit, or accept rows as old as its `ttl` ([ADR-010](docs/adr/ADR-010-result-cache.md)).
- While a transaction is open, `executeCacheQuery()` stores nothing, because its rows may be undone. It still reads an entry that is there, so use `executeQuery()` for rows that the transaction has changed ([ADR-010](docs/adr/ADR-010-result-cache.md)).
- The schema inspector reads the schema; it does not change it ([ADR-008](docs/adr/ADR-008-schema-inspector-read-only.md)). What an index says of an expression or a condition is the text of the server: the words differ between two servers, and from those you wrote.

**Tested servers**

- CI runs PostgreSQL 16, MariaDB 10.11 and 11.8, MySQL 8.4 and SQLite, and the tests of TLS against PostgreSQL and MariaDB. It does not run other versions of the servers ([Platform support](#platform-support)).

## Architecture

| Layer      | Files | Purpose                                   |
|------------|------:|-------------------------------------------|
| Contract   | 13    | The interfaces that applications and extensions use |
| Driver     | 12    | PDO drivers, TLS options, wrappers and exception converters |
| Core\Connection | 7     | Transactions, savepoints, advisory locks, events; registry, factory, read/write routing |
| Cache      | 3     | Result cache profile and cached result    |
| Query      | 5     | Entity-agnostic SQL query builder         |
| Core\Middleware | 4     | Decoration: logging, profiling, tenancy, retry |
| Platform   | 4     | SQL dialect abstraction                   |
| Type       | 21    | PHP↔DB type conversion registry           |
| Schema     | 4     | Read-only metadata introspection          |
| ValueObject| 8     | Immutable configuration and metadata objects |
| Enum       | 7     | Driver, parameter, column and isolation types |
| Event      | 6     | PSR-14 connection, query and transaction events |
| Exception  | 45    | One final class for each failure, and the interfaces that group them |
| Resilience, DSN | 2 | Retry policy; DATABASE_URL parser     |
| **Total**  | **141** |                                         |

## Ecosystem

| Package | How it relates |
|---|---|
| [`kariricode/contract`](https://github.com/KaririCode-PHP/contract) | the exception families and the retry policy used here |
| [`kariricode/tenancy`](https://github.com/KaririCode-PHP/tenancy) | resolves the tenant of a request, and sets the schema or the row-level security of a connection of this package |
| [`kariricode/query-filter`](https://github.com/KaririCode-PHP/query-filter) | compiles the filters of a REST request into the query builder |
| [`kariricode/cache`](https://github.com/KaririCode-PHP/cache), [`kariricode/logging`](https://github.com/KaririCode-PHP/logging), [`kariricode/event-dispatcher`](https://github.com/KaririCode-PHP/event-dispatcher) | optional PSR-16, PSR-3 and PSR-14 implementations |
| [`kariricode/orm`](https://github.com/KaririCode-PHP/orm) | maps objects to tables, with connections of its own: an application that uses both opens two |

## Errors

Every failure has a final class and a code of its own. It implements `KaririCode\Database\Exception\DatabaseException`, the interface of its group and the `kariricode/contract` family that says who can fix it (KaririCode Specification 4.11.0 §8.4), so an edge maps it without knowing this package:

| Group to catch | `Runtime`: the server or its data | `Configuration`: the code, the schema or the setup |
|---|---|---|
| `ConnectionException` | `ConnectionFailedException` 6010, `ConnectionLostException` 6011, `TooManyConnectionsException` 6015 | |
| `QueryException` | `ConstraintViolationException` 6031, `UniqueViolationException` 6032, `ForeignKeyViolationException` 6033, `NotNullViolationException` 6034, `DeadlockException` 6035, `LockTimeoutException` 6036, `PreparationFailedException` 6038, `ExecutionFailedException` 6039 | `InvalidStatementException` 6030, `ParameterMismatchException` 6037, `InvalidBuilderStateException` 6040, `MissingColumnException` 6041, `IntrospectionFailedException` 6102 |
| `TransactionException` | `CommitFailedException` 6062, `AdvisoryLockNotAcquiredException` 6063 | `NoActiveTransactionException` 6060 |
| `TypeConversionException` | `UnreadableValueException` 6120 | `UnwritableValueException` 6122 |
| `ConfigurationException` | | `CredentialsRejectedException` 6012, `DatabaseNotFoundException` 6013, `InvalidDsnException` 6016, `UnknownDsnSchemeException` 6017, `ConnectionNotConfiguredException` 6018, `InvalidCharsetException` 6019, `UnknownDriverException` 6020, `UnusableTlsOptionException` 6021, `UnknownTypeException` 6121 |
| `PlatformException` | | `UnsupportedFeatureException` 6080, `SavepointsNotSupportedException` 6081, `SchemasNotSupportedException` 6082, `AdvisoryLocksNotSupportedException` 6083 |
| `SchemaException`, for schema tools built on this package, which does not throw it itself | | `TableNotFoundException` 6100, `ColumnNotFoundException` 6101 |

A `Configuration` failure is HTTP 500; a `Runtime` one is 503 or 500. A statement on a table that does not exist is `InvalidStatementException` on the servers and `ExecutionFailedException` on SQLite, which does not tell it from its other errors.

Messages carry a `[DB_nnnn]` code and never echo SQL, driver text, DSNs or values; the driver error stays on `getPrevious()`. What a handler may need is typed: `$sqlState` of a `QueryException`, `$phpType` and `$dbType` of a `TypeConversionException`, `$feature` of `UnsupportedFeatureException` and `$option` of `UnusableTlsOptionException`. Full map: [SPEC-001 §12](docs/spec/SPEC-001-database-abstraction-layer.md#12-error-codes-and-ecosystem-registry).

Driver errors are converted where they happen ([ADR-004](docs/adr/ADR-004-semantic-exception-conversion.md)): a duplicate key is `UniqueViolationException` on every vendor, wrong credentials are `CredentialsRejectedException`, and a server that cannot be reached is `ConnectionFailedException`. No `PDOException` reaches the caller, except from the PDO object that `nativeConnection()` returns.

## Conformance

This revision declares KaririCode Specification 4.11.0, ARFA 1.3 level 1 and ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`). Its quality record is [QD-V4110-COMPLIANCE](docs/quality/QD-V4110-COMPLIANCE.md).

| Standard | Declared in `composer.json` |
|---|---|
| KaririCode Specification | 4.11.0 |
| ARFA | 1.3, level 1 |
| OWASP ASVS | 5.0, level 2 |
| Error codes | 6000–6199 |

The ASVS 5.0 requirements, one by one, with the tests behind them:
[SECURITY.md](SECURITY.md#asvs-50-requirement-map).

## Compatibility

The 110 public types tagged `@api` are covered: within a major version, a release does not remove or rename a type, a public method, a public property, a constant or an enum case, does not change a signature in a way that breaks a caller, does not narrow what a method accepts and does not add an exception that the method does not document (KaririCode Specification 4.11.0 §32.3). 5.2.0 made an exception of its own, which the Specification does not provide for: it refuses some inputs that 5.1.1 accepted, because they were a security risk or gave a wrong value. [ADR-019](docs/adr/ADR-019-inputs-refused-since-5-2.md) lists them all with their reasons. The 31 types tagged `@internal` are implementation: other packages do not use them, and they may change in any release. Message texts, performance and cache or serialized formats are not part of the promise.

## Upgrading from 5.x

A `catch` of `QueryException`, `ConnectionException` or another group takes what it took in 5.x, and the codes are the same, so code that only handles failures changes little:

| In 5.x | In 6.0 |
|---|---|
| `catch (QueryException $e)` and then `$e->getCode() === 6032` | works as before; `catch (UniqueViolationException)` says the same |
| `throw QueryException::uniqueViolation()`, and every other named constructor of a group | the one of the final class ([SPEC-001 §12](docs/spec/SPEC-001-database-abstraction-layer.md#12-error-codes-and-ecosystem-registry) lists them): `UniqueViolationException::byStatement()` |
| `TypeConversionException::conversionFailed()` in a type of your own | `UnreadableValueException::forType()` for a value that was read, `UnwritableValueException::forType()` for one to write |
| code 6120 for a value that a type cannot write | code 6122 |
| `catch (Runtime $e)` of `kariricode/contract` for 6030, 6037, 6040, 6041, 6060 and 6102 | these are `Configuration`: a change of the code or of the setup ends them, a second try does not |
| `catch (NotFound $e)` for a missing table or column (6100, 6101) | `catch (SchemaException $e)` |
| `$feature` of every `PlatformException` | `$feature` of `UnsupportedFeatureException`; the other three say it with their names |
| a platform of your own with `setTransactionIsolationSql()` | the method is `transactionIsolationSql()` |
| `isNull()` and `isNotNull()` of the expression builder | `nullCondition()` and `notNullCondition()` |

Queries, transactions, dates, booleans and the result cache change in a few cases too. The [changelog](CHANGELOG.md) lists each one with what to do about it.

## Development

The tools come from
[KaririCode Devkit](https://github.com/KaririCode-PHP/devkit) (`kcode`), with
the configs committed at the root; the package has no `require-dev`, Docker or
Makefile. Install once the release that [ci.yml](.github/workflows/ci.yml) pins
by version and SHA-256, then run the commands below.

```bash
composer install     # the runtime dependencies, from composer.lock
kcode init           # the toolchain pinned in devkit.php, into .kcode/
composer check       # style, PHPStan, Psalm, complexity, the suites, mutation
composer security    # validate, audit of both locks, secret scan, refusal tests
composer perf-cachegrind  # instruction lanes of a query and of the builder (needs Valgrind)
composer sbom        # CycloneDX 1.5 to sbom.cdx.json
```

An application queries its database while it serves requests, so `composer
perf-cachegrind` keeps the speed of a query through the connection stack and of
the query builder: it counts the instructions of the lanes in
[tools/quality](tools/quality), with OPcache and with the JIT, and fails when
one grows more than 1% over the baseline committed in
`tools/quality/devkit-instructions.json` (KaririCode Specification 4.11.0 §13.4;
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
| [ADR-017](docs/adr/ADR-017-specification-4-8-1.md) | Specification 4.8.1: a class for each failure, families, names, instruction lanes |
| [ADR-018](docs/adr/ADR-018-verified-tls.md) | Verified TLS to the server |
| [ADR-019](docs/adr/ADR-019-inputs-refused-since-5-2.md) | Inputs refused since 5.2.0 |
| [Quality records](docs/quality) | The measurements of each release |
| [Competitive Analysis](docs/COMPETITIVE-ANALYSIS.md) | The design of March 2026 beside Doctrine DBAL and Laravel |
| [Gap Analysis](docs/GAP-ANALYSIS-BEST-IN-CLASS.md) | What that design lacked, for this package and NoSQL |
| [Gap Closure](docs/GAP-CLOSURE-VERIFICATION.md) | How each of those gaps was closed or deferred |
| [Critical Review](docs/CRITICAL-REVIEW.md) | The review of the first design |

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

[MIT](LICENSE) © Walmir Silva / KaririCode Framework
