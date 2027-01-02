# SPEC-001 — KaririCode\Database

| Field             | Value                                    |
|-------------------|------------------------------------------|
| Status            | Final                                    |
| Date              | 2026-03-08, revised 2027-01-02 for 6.0.0 |
| ARFA Version      | 1.3                                      |
| Conformance Level | 1                                        |
| Error Code Range  | DB-6000–6199                             |

This document describes the source in `src/`. Where they differ, the source and its docblocks are right.

---

## §1 Purpose and Scope

SQL-only database abstraction layer for the ORM, DataFlow and Tenancy packages. NoSQL is `kariricode/nosql`.

## §2 Contract Catalog

### §2.1 Contracts (13 interfaces)

**Connection** — the API that applications use:
- `executeQuery(string $sql, array $params = [], array $types = []): Result`
- `executeCacheQuery(string $sql, array $params, array $types, CacheProfile $cacheProfile): Result`
- `executeStatement(string $sql, array $params = [], array $types = []): int`
- `beginTransaction(): void`, `commit(): void`, `rollBack(): void`
- `transactional(callable $callback): mixed`
- `isTransactionActive(): bool`, `transactionNestingLevel(): int`
- `createSavepoint(string $name): void`, `releaseSavepoint(string $name): void`, `rollBackSavepoint(string $name): void`
- `setTransactionIsolation(TransactionIsolationLevel $level): void`, `transactionIsolation(): TransactionIsolationLevel`
- `advisoryLock(int $key): void`, `tryAdvisoryLock(int $key): bool`, `releaseAdvisoryLock(int $key): bool`
- `platform: Platform`, `nativeConnection(): object`
- `createQueryBuilder(): QueryBuilder`
- `lastInsertId(?string $name = null): string`, `ping(): bool`
- `insert(string $table, array $data, array $types = []): int`
- `update(string $table, array $data, array $criteria, array $types = []): int`
- `delete(string $table, array $criteria, array $types = []): int`

**PrimaryConnection** — a `Connection` that `ReadWriteConnection` can follow as its primary; `DefaultConnection` and `ReadWriteConnection` implement it, and a decorator of an application can:
- `refusesStatements(): bool`, whether a transaction is over and a caller still has to end it
- `createQueryBuilderFor(Connection $connection): QueryBuilder`, whose statements run on `$connection`

**Result** — the rows of a query:
- one row: `fetchAssociative(): array|false`, `fetchNumeric(): array|false`, `fetchOne(): mixed`
- every row: `fetchAllAssociative()`, `fetchAllNumeric()`, `fetchFirstColumn()`, `fetchAllKeyValue()`, `fetchAllAssociativeIndexed()`, each `: array`
- one at a time: `iterateAssociative()`, `iterateNumeric()`, `iterateColumn(int $index = 0)`, `iterateKeyValue()`, `iterateAssociativeIndexed()`, each `: \Generator`
- `rowCount(): int`, `columnCount(): int`, `free(): void`

**QueryBuilder** — each method that adds a clause returns `static`:
- `select(string ...$columns)`, `distinct(bool $flag = true)`, `from(string $table, ?string $alias = null)`; a `SELECT` without `from()` has no `FROM`
- `insert(string $table)`, `values(array $values)`, `bulkValues(array $rows)`
- `update(string $table, ?string $alias = null)`, `set(string $column, string $value)`, where `$value` is SQL
- `delete(string $table, ?string $alias = null)`; an alias needs MySQL 8.0.16 or MariaDB 11.6, and an older server refuses the statement (6030)
- `where(string $predicate)`, `andWhere(string $predicate)`, `orWhere(string $predicate)`
- `innerJoin()`, `leftJoin()`, `rightJoin()`, each `(string $fromAlias, string $table, string $alias, string $condition)`
- `groupBy(string ...$columns)`, `addGroupBy(string ...$columns)`, `having(string $predicate)`, `andHaving(string $predicate)`
- `orderBy(string $column, string $direction = 'ASC')`, `addOrderBy(string $column, string $direction = 'ASC')`
- `setMaxResults(?int $limit)`, `setFirstResult(int $offset)`; a negative number is refused (6040), and `null` removes the limit
- `union(string|self $query)`, `addUnion(string|self $query, UnionType $type = UnionType::Distinct)`; without `union()`, the second adds to the `SELECT` of the builder, or begins the union when there is none
- `with(string $name, string|self $query, bool $recursive = false)`
- `setParameter(int|string $key, mixed $value, ?int $type = null)`
- `createNamedParameter(mixed $value, ?int $type = null, ?string $placeHolder = null): string`
- `createPositionalParameter(mixed $value, ?int $type = null): string`
- `sql(): string`, `parameters(): array`, `parameterTypes(): array`
- `executeQuery(): Result`, `executeStatement(): int`

**Platform** — the SQL that differs between databases:
- `version: PlatformVersion`
- `quoteIdentifier(string $identifier): string`
- `getLimitSql(string $query, ?int $limit, ?int $offset = null): string`
- `currentTimestampSql(): string`
- `getUpsertSql(string $table, array $columns, array $conflictColumns): string`
- `getBulkInsertSql(string $table, array $columns, int $rowCount): string`
- `transactionIsolationSql(TransactionIsolationLevel $level): string`
- `getBooleanLiteral(bool $value): string`
- `getAdvisoryLockSql(int $key): string`, `getTryAdvisoryLockSql(int $key): string`, `getReleaseAdvisoryLockSql(int $key): ?string`
- `getSetSchemaPathSql(string $schema): string`; a name that the server would take for another is refused (§3.3)
- `supportsSavepoints()`, `supportsSchemas()`, `supportsReturning()`, `supportsAdvisoryLocks()`, `supportsCommonTableExpressions()`, `supportsJsonOperations()`, each `: bool`
- `maxPlaceholders(): int` (MySQL, MariaDB and PostgreSQL 65535; SQLite 32766, and 999 before 3.32)

**The driver side:**
- `Driver`: `connect(ConnectionParams $params): DriverConnection`
- `DriverConnection`: `prepare(string $sql): Statement`, `exec(string $sql): int`, `lastInsertId(?string $name = null): string`, `beginTransaction(): void`, `commit(): void`, `rollBack(): void`, `nativeConnection(): object`
- `Statement`: `bindValue(int|string $param, mixed $value, int $type = 2): void`, `execute(?array $params = null): Result`
- `Middleware`: `wrap(Driver $driver): Driver`
- `ExceptionConverter`: `convert(\Throwable $exception, ?string $sql = null): DatabaseException`

**The rest:**
- `TypeConverter`: `convertToDatabaseValue()`, `convertToPhpValue()`, `getSqlDeclaration()` (§2.4)
- `SchemaInspector`: `listTableNames()`, `listTableColumns()`, `listTableIndexes()`, `listTableForeignKeys()`, `tableExists()`, each with an optional `$schema` (§3.3). An `IndexMetadata` names the columns in the order of the index, with an empty string for a part that is an expression, such as `lower(email)`, whose text is in `expressions` under the same place. `condition` is that of a partial index, and `included` the columns that PostgreSQL only stores with it (`INCLUDE`). On SQLite the index of a `UNIQUE` constraint is no primary key, and generated columns are in the list of the columns. A `ForeignKeyMetadata` pairs its columns by position; a key of SQLite that names no column has those of the primary key that it refers to
- `DataStoreEvent`: the marker of every event (§2.3)

### §2.2 Types without a contract

**CacheProfile** (readonly value object, `Core\Cache`):
- `ttl: int` in seconds; 0 leaves it to the store
- `key: ?string`; null means a hash of the SQL, the parameters, their types and the scope of the connection
- `cache: ?CacheInterface`, a PSR-16 store; null means the default store of the `DefaultConnection`
- `generateCacheKey(string $sql, array $params, array $types, string $scope = ''): string`

**CachedResult** implements `Result` over the rows from the store; `free()` releases them. Like the result of a query it has one cursor, so each `fetch*()` and `iterate*()` goes on from the current row, and it refuses a NULL as a key (6120). The store holds the names of the columns once and the rows as lists, so each `fetch*()` gives what the result of the query gives, also for two columns with one name. An entry of another shape, such as that of 5.x, is a miss.

**PlatformVersion** (readonly value object):
- `vendor: string` (`mysql`, `mariadb`, `postgresql` or `sqlite`), `major: int`, `minor: int`, `patch: int`
- `isMySQL(): bool`, `isMariaDb(): bool`, `isPostgreSql(): bool`, `isSqlite(): bool`
- `gte(int $major, int $minor = 0): bool`

`ConnectionParams` and `DsnParser` are in §7.

### §2.3 Events

| Event | Properties | Dispatched by |
|---|---|---|
| `ConnectionEstablished` | `connectionName`, `driverType`, `durationMs` | `ConnectionFactory` |
| `QueryExecuted` | `sql`, `params`, `types`, `executionTimeMs`, `rowCount` | `DefaultConnection` |
| `TransactionBegun` | `nestingLevel` | `DefaultConnection` |
| `TransactionCommitted` | `nestingLevel` | `DefaultConnection` |
| `TransactionRolledBack` | `nestingLevel`, `toSavepoint` | `DefaultConnection` |
| `ConnectionError` | `exception`, `sql`, `params` | `ConnectionFactory` for a failed connect, `DefaultConnection` for a failed statement |

They go to a PSR-14 `EventDispatcherInterface` (§8).

### §2.4 Enums and types

| Enum | Backed by | Cases |
|---|---|---|
| `DriverType` | `string` | `PdoMysql`, `PdoPgsql`, `PdoSqlite` |
| `ParameterType` | `int` | `NULL` 0, `INTEGER` 1, `STRING` 2, `BINARY` 3, `BOOLEAN` 5, `ASCII` 17 |
| `TransactionIsolationLevel` | `int` | `ReadUncommitted` 1, `ReadCommitted` 2, `RepeatableRead` 3, `Serializable` 4 |
| `ReferentialAction` | `string` | `Cascade`, `SetNull`, `SetDefault`, `Restrict`, `NoAction` |
| `FetchMode` | – | `Associative`, `Numeric`, `FirstColumn`, `KeyValue` |
| `ColumnType` | – | 16 cases, `Integer` to `Uuid` |
| `UnionType` | – | `Distinct`, `All` |

A value without a type is bound as `STRING`, where PDO writes `false` as an empty string. A float bound as `STRING`, `ASCII` or `BINARY` is the shortest text that gives the same float back, such as `1234567890123.45`, `0.30000000000000004` or `1.0E+25`, whatever `precision` and `serialize_precision` are set to; the types that return text, the documents of `json` and the array keys write a float the same way. A host that fixes `serialize_precision` in its pool, or disables `ini_set()`, keeps the digits of its setting in a `json` document. `INF` and `NAN` go as these words. SQLite may read a text of 16 or 17 digits as the float next to it.

`TypeRegistry` holds 18 converters, and `register()` adds others or replaces them. A text that is no value of its type is refused, with 6120 when it is read and with 6122 when it is written (ADR-007; ADR-017):

| Type | What it reads | PHP value |
|---|---|---|
| `integer`, `smallint` | an integer within the range of PHP | `int` |
| `bigint` | a number | `string` |
| `decimal` | a number, and `NaN` and `Infinity` of PostgreSQL | `string` |
| `float` | a number within the range of a float | `float` |
| `boolean` | a number, or `t`, `true`, `y`, `yes`, `on` and their opposites, read and written | `bool` |
| `date`, `datetime`, `datetimetz` | an existing day, with or without a time, a fraction and an offset, as the servers write it; any other spelling, such as `2026/11/27`, is refused | `\DateTimeImmutable`; without an offset in the time zone of PHP, but `datetimetz` on MySQL and MariaDB, which keep no offset, is written and read in UTC |
| `time` | a time of day, up to `24:00:00` | `\DateTimeImmutable` on 1970-01-01; `24:00:00` is the midnight after it |
| `dateinterval` | an ISO 8601 duration. The type writes a `-` at each negative part, and one in front for an inverted interval, which PostgreSQL does not read as an `INTERVAL` | `\DateInterval` of the parts from years to seconds |
| `json` | a JSON document | arrays and scalars |
| `string`, `ascii_string`, `text`, `uuid` | any text, unchecked | `string` |
| `binary`, `blob` | any bytes | `string` |

## §3 Driver Layer

Three drivers over PDO. Each uses the PDO subclass of its database (`Pdo\Mysql`, `Pdo\Pgsql`, `Pdo\Sqlite`), which `nativeConnection()` returns:

```php
// illustrative — $params names a MySQL server
use KaririCode\Database\Core\Driver\PdoMySqlDriver;

(new PdoMySqlDriver())->connect($params)->nativeConnection();   // Pdo\Mysql
```

`ConnectionFactory` reads `PDO::ATTR_SERVER_VERSION` after the connect and turns it into the `PlatformVersion` of the platform.

A failure is an exception in every PDO error mode: `driverOptions` may set another one, and the exception then has a code that says less (6037, 6038, 6039).

### §3.1 Exception Conversion

`AbstractExceptionConverter` handles the standard SQLSTATE codes, and the converter of each driver adds the codes of its vendor (ADR-004). A session that the server closed is 6011 on every server; PostgreSQL tells it in the message, which is matched in English, and PDO in the state of the connection, in every language.

### §3.2 Transport

`TlsOptions` turns what `ConnectionParams` ask of the transport into the terms of each driver; a request is applied or refused (6021), never dropped (ADR-018):

| Request | PostgreSQL | MySQL and MariaDB |
|---|---|---|
| `tlsCaFile` | `sslmode=verify-full`, `sslrootcert` and `gssencmode=disable`, over any other value | `ATTR_SSL_CA`, `ATTR_SSL_VERIFY_SERVER_CERT` and an empty `ATTR_SSL_CAPATH`, over any other value |
| `ssl*` in `options` | to libpq as written, except `sslpassword`, which is refused; `verify-full` when no `sslmode` that needs TLS comes with it, and `gssencmode=disable` when no other comes | refused |
| `channel_binding`, `gssencmode` in `options` | to libpq as written | refused |
| `tls*`, `useSSL`, `requiressl` and other spellings in `options` | refused | refused |
| `ATTR_SSL_*` in `driverOptions` | – | to PDO as written; `ATTR_SSL_VERIFY_SERVER_CERT` alone, which starts no TLS, is refused; with `ATTR_PERSISTENT` they name the pool |
| any of them, for a Unix socket or a `host` that could hide one | refused: libpq would ignore it | `tlsCaFile` fails to connect (6010) |
| a value such as `disable`, `prefer` or `false` | no change | no change |
| nothing | libpq's `prefer`: TLS if offered, server not checked | plain text |

### §3.3 Names that choose the data

The name of a schema or a database decides which rows a session reads. PostgreSQL and MySQL take some names for another one without an error: PostgreSQL uses the first 63 bytes only, and in a `search_path` it reads `$user` as the schema named after the account; MySQL knows no character beyond U+FFFF, such as an emoji, in a name. Such a name is refused (6013) before anything is sent, so no session opens with it, and an open one keeps its schema (ADR-019):

| Name | PostgreSQL | MySQL and MariaDB |
|---|---|---|
| the tenant of `TenancyMiddleware`, the argument of `getSetSchemaPathSql()` | refused: more than 63 bytes, and `$user` | refused: a character beyond U+FFFF and, in a tenant, a byte that is no UTF-8; the server refuses more than 64 characters (6030) |
| `$schema` of `SchemaInspector` | refused: more than 63 bytes | compared whole |
| `database` of `ConnectionParams` | refused: more than 63 bytes, and what the driver cannot carry: a NUL byte, `;`, `user=` and `password=` | refused: a NUL byte, a character beyond U+FFFF, a byte that is no UTF-8, and more than 192 bytes, where MySQL would cut it; the server refuses the others of more than 64 characters (6010) |

- Bytes are counted, not characters: 31 characters of two bytes fit in 63, and 32 do not. With an empty `charset`, or another one than UTF-8, the middleware counts three for each byte that is not ASCII, the most that it can take on the server, so it refuses a few names that would fit. `getSetSchemaPathSql()` and the inspector do not know the charset and take the name as UTF-8.
- 63 is the limit of a standard build, as `SHOW max_identifier_length` says. A server that is built with another one is not covered: a lower limit still cuts names, and a higher one gets no longer name, so rename the schema or the database there. Nor is a database in an encoding that needs more bytes for a character than UTF-8, such as EUC_JP. On MySQL a name in another `charset` than UTF-8 is not checked.
- Left to the application: PostgreSQL also cuts the name of an account, where the password decides, and that of a table, so a table name that is made of a tenant's has to fit. On MySQL such a table name can have no character beyond U+FFFF; MariaDB refuses one.

## §4 Connection Layer

### §4.1 Result Cache

```php
// illustrative — $conn and $psr16Cache come from your application
use KaririCode\Database\Core\Cache\CacheProfile;

$sql = 'SELECT id, name FROM users WHERE status = ?';
$profile = new CacheProfile(ttl: 300, cache: $psr16Cache);
$rows = $conn->executeCacheQuery($sql, ['active'], [], $profile)->fetchAllAssociative();

// after the commit of a write that changes those rows; $conn is a DefaultConnection
$psr16Cache->delete($conn->resultCacheKey($sql, ['active'], [], $profile));
```

The default key is `sha256(serialize([scope, sql, params, types]))`, with a float as the text of §2.4, where the scope is the driver, server, database, user, charset and `TenancyMiddleware` schema that the connection opened with, so connections that may see other rows never share an entry (ADR-010). On a hit the rows come back in a `CachedResult`. On a miss, or when the entry is not a list of rows, the query runs and its rows are stored, unless a transaction is open on the session: they may be undone. Without a store in the profile or in the connection, the query runs each time.

### §4.2 Transaction Isolation

```php
// illustrative — $conn comes from your application or an earlier example
use KaririCode\Database\Enum\TransactionIsolationLevel;

$conn->setTransactionIsolation(TransactionIsolationLevel::Serializable);
// MySQL: SET SESSION TRANSACTION ISOLATION LEVEL SERIALIZABLE
// PostgreSQL: SET default_transaction_isolation TO 'serializable'
```

The level holds for the transactions that the session begins afterwards. Set it outside a transaction: PostgreSQL undoes it with a rollback, and `transactionIsolation()` still returns the level that was asked for. SQLite has `ReadUncommitted` and `Serializable` only (6080 otherwise).

### §4.3 ReadWriteConnection

`executeQuery()` and `executeCacheQuery()` go to one replica, picked at random on the first read and kept. Statements, transactions, locks, savepoints and the query builder go to the primary. A transaction keeps every read on the primary until its outermost boundary has ended, and with `sticky: true`, the default, a write keeps later reads there too, also one through the query builder. `ensureConnectedToPrimary()` and `ensureConnectedToReplica()` choose by hand; the second changes nothing inside a transaction (ADR-006).

### §4.4 Health Check

`Connection::ping()` runs `SELECT 1` and returns a boolean. `ConnectionRegistry::healthCheck()` opens and pings each configured connection and returns `array<string, bool>`.

### §4.5 The end of a transaction

A callback of `transactional()` that committed or rolled back its own transaction has none: its statements are refused (6060) until it begins another one. After any failure the transaction of the caller is intact, or nothing of it is stored: the level is 0, and statements, savepoints, locks, begin and commit are refused (6060) until each open boundary is ended. `ServerTransaction` asks the server whether the transaction is still there, `ObservedResult` reports a failure that comes with the rows, and `TransactionBoundaries` keeps what the caller opened. ADR-005 has the rules, the questions for each server and the two failures that PDO hides.

## §5 Query Builder

### §5.1 Bulk Insert

```php
// illustrative — $conn comes from your application or an earlier example
$affected = $conn->createQueryBuilder()
    ->insert('users')
    ->bulkValues([
        ['name' => 'Alice', 'email' => 'alice@example.com'],
        ['name' => 'Bob', 'email' => 'bob@example.com'],
    ])
    ->executeStatement();
// INSERT INTO users (name, email) VALUES (?, ?), (?, ?)
```

The rows are split into as many statements as `Platform::maxPlaceholders()` needs, and the result is the sum of their rows. Run it in a transaction: without one, the statements before a failed one stay.

### §5.2 Inner queries

`with()`, `union()` and `addUnion()` take the SQL of another builder and its parameters, each under a new name (`:dcInner1`, `:dcInner2`), so that two queries can use one name for two values. What the inner builder looks like afterwards does not matter. A placeholder without a value in the inner builder keeps its name, for a parameter of the outer one. Texts, quoted names, comments and casts are left alone, in the way of the server. Positional parameters of the inner builder get names too; an outer builder that has positional ones refuses those of another builder (6037), because PDO reads one kind in a statement.

### §5.3 Conditions

```php
// illustrative — $conn comes from your application or an earlier example
$conn->createQueryBuilder()->select('id')->from('orders')
    ->where('tenant = :tenant')
    ->andWhere('status = 1 OR owner = :user')
    ->sql();
// SELECT id FROM orders WHERE tenant = :tenant AND (status = 1 OR owner = :user)
```

The predicates of `where()`, `andWhere()` and `orWhere()` are written in the order of the calls, and SQL reads `AND` before `OR`: `where('a')->orWhere('b')->andWhere('c')` is `a OR b AND c`, which means `a OR (b AND c)`. For the other meaning put both in one predicate: `where('a OR b')->andWhere('c')`.

With more than one, a predicate that has `OR`, `XOR` or `||` at its top level is put in parentheses, and so is one that has them and cannot be read without the dialect, such as one with a comment. Any other keeps its text, and so does a predicate alone. `having()` and `andHaving()`, and the groups of `ExpressionBuilder`, do the same (ADR-009).

## §6 Platform Layer

```php
// illustrative — $conn comes from your application or an earlier example
$platform = $conn->platform;                 // MySqlPlatform, PostgreSqlPlatform or SqlitePlatform
$platform->version;                          // PlatformVersion { vendor: 'mariadb', major: 10, minor: 11, patch: 6 }
$platform->supportsReturning();              // MariaDB 10.5, PostgreSQL, SQLite 3.35
$platform->supportsCommonTableExpressions(); // MySQL 8.0, MariaDB 10.2, PostgreSQL, SQLite 3.8
$platform->supportsJsonOperations();         // MySQL 5.7, MariaDB 10.2, PostgreSQL 9.4, SQLite 3.38
```

One class serves every version of a database and asks its `PlatformVersion` (ADR-003).

## §7 DSN Parser

```php
use KaririCode\Database\DsnParser;

$parser = new DsnParser();
$params = $parser->parse('mysql://app:pw@localhost:3306/myapp?charset=utf8mb4');
// ConnectionParams { driver: 'pdo_mysql', host: 'localhost', port: 3306, database: 'myapp', ... }

// Custom scheme mapping
$parser = new DsnParser(['mariadb' => 'pdo_mysql', 'cockroach' => 'pdo_pgsql']);
$params = $parser->parse('cockroach://user:pw@crdb:26257/mydb');
```

The schemes are `mysql`, `mariadb`, `pgsql`, `postgres`, `postgresql`, `sqlite` and the `pdo_*` names. User, password, options and the path of an SQLite file are percent-decoded once; the database name of a server is taken as written, within the limits of §3.3. A raw `#` in the DSN of a server is refused (6016).

What each driver reads of a DSN:

| Part | PostgreSQL | MySQL and MariaDB | SQLite |
|---|---|---|---|
| user, password, host, port | yes | yes | ignored |
| path | the database | the database | the file, or `:memory:` |
| `charset` | the encoding of the client; `utf8mb4` and `utf8` mean `UTF8` | the charset of the connection | ignored |
| `tls_ca_file` | yes (§3.2) | yes (§3.2) | ignored: there is no network |
| `ssl*`, `channel_binding`, `gssencmode` | yes (§3.2) | refused (§3.2) | ignored |
| `tls*`, `useSSL`, `requiressl` and the like | refused (§3.2) | refused (§3.2) | ignored |
| any other, such as `application_name`, `connect_timeout` or `mode` | ignored | ignored | ignored |

An ignored option stays in `ConnectionParams::$options` for the application. PDO attributes, such as a timeout, go in `ConnectionParams::$driverOptions`, which a DSN cannot carry.

## §8 Connection Events

```php
// illustrative — $dispatcher is a PSR-14 dispatcher of your application
use KaririCode\Database\Core\Connection\ConnectionFactory;

$factory = new ConnectionFactory(middlewares: [], eventDispatcher: $dispatcher);
```

The events are readonly value objects that implement `DataStoreEvent`. `QueryExecuted` and `ConnectionError` carry the bound values.

## §9 Source Layout

| Folder of `src/` | Files | Types |
|---|---:|---|
| `Contract/` | 13 | §2.1 |
| `Core/Cache/` | 3 | `CacheProfile`, `CachedResult`, `ColumnarResult` |
| `Core/Connection/` | 7 | `ConnectionFactory`, `ConnectionRegistry`, `DefaultConnection`, `ObservedResult`, `ReadWriteConnection`, `ServerTransaction`, `TransactionBoundaries` |
| `Core/Driver/` | 12 | `PdoMySqlDriver`, `PdoPgSqlDriver`, `PdoSqliteDriver`, `TlsOptions`; `Pdo/` with `PdoConnection`, `PdoStatement`, `PdoResult`, `SilentFailure`; `ExceptionConverter/` with the abstract one and one for each driver |
| `Core/Middleware/` | 4 | `LoggingMiddleware`, `ProfilingMiddleware`, `RetryMiddleware`, `TenancyMiddleware` |
| `Core/Platform/` | 4 | `MySqlPlatform`, `PostgreSqlPlatform`, `SqlitePlatform`, `PostgreSqlName` |
| `Core/Query/` | 5 | `SqlQueryBuilder`, `ExpressionBuilder`, `CompositeExpression`, `TakenQuery`, `WholePredicate` |
| `Core/Resilience/` | 1 | `TransientFailureRetryPolicy` |
| `Core/Schema/` | 4 | an inspector for each database, `SqliteIndexStatement` |
| `Core/Type/` | 21 | `TypeRegistry`, its 18 converters, `ScalarValue`, `DateTimeText` |
| `Enum/` | 7 | §2.4 |
| `Event/` | 6 | §2.3 |
| `Exception/` | 9 | §12, and the interface `DatabaseException` |
| `ValueObject/` | 8 | `ConnectionParams`, `PlatformVersion`, `ResultRow`, `QueryResult`, and the metadata of a table, column, index and foreign key |
| `DsnParser.php` | 1 | §7 |

## §10 ARFA 1.3

`composer.json` declares ARFA 1.3 level 1, and `tests/Conformance/ArfaConformanceTest.php` checks the source. The four backed enums carry the values of PDO or of SQL (E-003).

## §11 Gaps closed by version 3 of this document

| Gap | Description | Section |
|---|---|---|
| DB-01 | Result cache (PSR-16) | §4.1 |
| DB-02 | One platform for each database, aware of its version | §6 |
| DB-03 | DSN parser | §7 |
| DB-04 | Transaction isolation level | §4.2 |
| DB-05 | Bulk insert | §5.1 |
| DB-07 | Connection events | §8 |
| DB-08 | PDO subclasses of PHP 8.4 | §3 |
| CROSS-01 | Health check and ping | §4.4 |
| CROSS-02 | `DataStoreEvent` | §8 |

## §12 Error Codes and Ecosystem Registry

Range **6000–6199**. Each failure is a final class with one code and the family of who can fix it, as Specification 4.8.1 §8.4 asks (ADR-017), and a named constructor for each rule. `ExceptionConformanceTest` enforces uniqueness, range, prefix and family, `ExceptionShapeTest` the shape, and `ErrorCodeTableTest` compares each row below with what its constructor builds.

Seven interfaces group the classes, so that one `catch` takes them together: `ConnectionException` (6010, 6011, 6015), `ConfigurationException` (6012, 6013, 6016–6021, 6121), `QueryException` (6030–6041, 6102), `TransactionException` (6060, 6062, 6063), `PlatformException` (6080–6083), `SchemaException` (6100, 6101) and `TypeConversionException` (6120, 6122). Until 5.2 these were the classes. The codes 6014, 6061 and 6084, which no release raised, went with 6.0.0 and stay unused.

| Code | Exception | Factory | Family | Message |
|---|---|---|---|---|
| 6010 | `ConnectionFailedException` | `toServer()` | Runtime | Could not connect to the database server. |
| 6011 | `ConnectionLostException` | `toServer()` | Runtime | The connection to the database server was lost. |
| 6012 | `CredentialsRejectedException` | `byServer()` | Configuration | The database server rejected the configured credentials. |
| 6013 | `DatabaseNotFoundException` | `onServer()` | Configuration | The configured database does not exist on the server. |
| 6013 | `DatabaseNotFoundException` | `nameNotSentWhole()` | Configuration | The driver or the server would cut or change the name of the database on the way. |
| 6013 | `DatabaseNotFoundException` | `nameOver63Bytes()` | Configuration | PostgreSQL uses the first 63 bytes of a name only, and this one is longer. |
| 6013 | `DatabaseNotFoundException` | `schemaNamedAfterAccount()` | Configuration | PostgreSQL reads "$user" as the schema that is named after the account. |
| 6013 | `DatabaseNotFoundException` | `characterMySqlDrops()` | Configuration | MySQL keeps only the characters of UTF-8 up to U+FFFF in a name. |
| 6013 | `DatabaseNotFoundException` | `tenantNotAString()` | Configuration | The resolver of the tenant gave a value that is no string. |
| 6013 | `DatabaseNotFoundException` | `withoutTenantOrDatabase()` | Configuration | A persistent session of MySQL needs a tenant or a configured database to go back to. |
| 6015 | `TooManyConnectionsException` | `onServer()` | Runtime | The database server refused the connection: too many connections. |
| 6016 | `InvalidDsnException` | `notAUri()` | Configuration | Invalid DSN: the value could not be parsed as a URI. |
| 6016 | `InvalidDsnException` | `withFragment()` | Configuration | Invalid DSN: what follows a raw # would be lost; write the character as %23. |
| 6017 | `UnknownDsnSchemeException` | `withoutDriver()` | Configuration | Unknown DSN scheme. |
| 6018 | `ConnectionNotConfiguredException` | `underName()` | Configuration | No connection is configured under the requested name. |
| 6019 | `InvalidCharsetException` | `ofConnection()` | Configuration | Invalid charset: only letters, digits, hyphen and underscore are allowed. |
| 6020 | `UnknownDriverException` | `ofConnection()` | Configuration | Unknown driver: the supported drivers are pdo_mysql, pdo_pgsql and pdo_sqlite. |
| 6021 | `UnusableTlsOptionException` | `named()` (`$option`) | Configuration | The driver cannot apply the TLS option named in $option: over a network set tlsCaFile, or tls_ca_file in a DSN, to a readable CA file; a Unix socket takes none. |
| 6030 | `InvalidStatementException` | `refusedByServer()` | Configuration | The statement has a syntax error or violates an access rule. |
| 6031 | `ConstraintViolationException` | `byStatement()` | Runtime | An integrity constraint was violated. |
| 6032 | `UniqueViolationException` | `byStatement()` | Runtime | A unique constraint was violated. |
| 6033 | `ForeignKeyViolationException` | `byStatement()` | Runtime | A foreign key constraint was violated. |
| 6034 | `NotNullViolationException` | `byStatement()` | Runtime | A NOT NULL constraint was violated. |
| 6035 | `DeadlockException` | `brokenByServer()` | Runtime | The transaction was chosen as a deadlock victim. |
| 6036 | `LockTimeoutException` | `whileWaiting()` | Runtime | Lock wait timeout exceeded. |
| 6037 | `ParameterMismatchException` | `withPlaceholders()` | Configuration | The bound parameters do not match the statement placeholders. |
| 6038 | `PreparationFailedException` | `inDriver()` | Runtime | The statement could not be prepared. |
| 6039 | `ExecutionFailedException` | `inDriver()` | Runtime | The statement failed to execute. |
| 6040 | `InvalidBuilderStateException` | `withoutStatement()` | Configuration | The query builder has no statement yet: begin with select(), insert(), update(), delete() or union(). |
| 6040 | `InvalidBuilderStateException` | `negativeRowCount()` | Configuration | The limit and the offset of a query are not negative. |
| 6040 | `InvalidBuilderStateException` | `innerSqlNotRead()` | Configuration | The placeholders in the SQL of an inner query could not be read. |
| 6041 | `MissingColumnException` | `inRow()` | Configuration | The result row lacks an expected column. |
| 6060 | `NoActiveTransactionException` | `onConnection()` | Configuration | There is no active transaction. |
| 6062 | `CommitFailedException` | `afterFailedStatement()` | Runtime | The transaction could not be committed. |
| 6063 | `AdvisoryLockNotAcquiredException` | `heldByAnotherSession()` | Runtime | The advisory lock was not acquired; another session holds it. |
| 6080 | `UnsupportedFeatureException` | `named()` (`$feature`) | Configuration | This platform does not support the feature: {$feature}. |
| 6081 | `SavepointsNotSupportedException` | `byPlatform()` | Configuration | This platform does not support savepoints. |
| 6082 | `SchemasNotSupportedException` | `byPlatform()` | Configuration | This platform does not support schemas. |
| 6083 | `AdvisoryLocksNotSupportedException` | `byPlatform()` | Configuration | This platform does not support advisory locks. |
| 6100 | `TableNotFoundException` | `inSchema()` | Configuration | The requested table does not exist. |
| 6101 | `ColumnNotFoundException` | `inTable()` | Configuration | The requested column does not exist. |
| 6102 | `IntrospectionFailedException` | `withoutDatabase()` | Configuration | The connection has no database selected: name the schema, or configure a database. |
| 6120 | `UnreadableValueException` | `forType()` (`$phpType`, `$dbType`) | Runtime | Cannot read a value of type {$phpType} as the type {$dbType}. |
| 6121 | `UnknownTypeException` | `underName()` | Configuration | No type converter is registered under the requested name. |
| 6122 | `UnwritableValueException` | `forType()` (`$phpType`, `$dbType`) | Configuration | Cannot write a value of type {$phpType} as the type {$dbType}. |

### Ecosystem registry (as recorded on 2026-10-04)

- **ORM 5200–5399** — reserved by this component's map and in use by kariricode/orm since 4.7.0.
- **Email ≥ 6200** — reserved. kariricode/nosql 4.1 (this repository's sibling) declares 6200–6399, which overlaps the reservation; the NoSQL range must move before either package is published.
- Open conflicts, to be resolved where the registry will live (the KC Cache proposal: kariricode/contract or the Specification): Runtime × I18n (both 9100–9199); CLI 9200–9399 × Tenancy 9200–9299; DataFlow start (5000 vs 5100).

