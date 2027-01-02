# Changelog

## [Unreleased]

### Added

- `PrimaryConnection`, which a decorator of your own around the primary of a `ReadWriteConnection` can implement:
  writes through its query builder are then seen, and no replica answers after the server has ended a transaction.
  Another `ReadWriteConnection` can be the primary too.
- `IndexMetadata` tells the condition of a partial index (`$condition`), the text of its expressions (`$expressions`)
  and the columns of `INCLUDE` (`$included`).
- A final class for each failure, such as `UniqueViolationException` (6032) and `DeadlockException` (6035), so a `catch`
  names the failure and needs no code. The README lists the 36 of them.

### Changed

- **Breaking:** `with()`, `union()` and `addUnion()` take the parameters of another builder along, with their types,
  under new names (`:dcInner1`). A parameter that you set on the inner builder and again on the outer one is one too
  many now: remove it from the outer one. On SQLite a forgotten one was read as NULL, without an error. A builder with
  positional parameters of its own refuses those of another one (6037).
- **Breaking:** after a callback of `transactional()` has committed or rolled back its own transaction, each of its
  statements is refused with 6060 until it begins another one. They were stored one by one, also when the caller got
  6060. A callback that works in batches calls `transactional()` for each of them.
- **Breaking:** the types `date`, `datetime`, `datetimetz` and `time` read only the spelling that the databases write.
  PHP read `01/02/2026` as 2 January and moved `Sat, 27 Nov 2026` to the 28th. The README shows how to register a type
  for a column with a format of its own.
- **Breaking:** the type `boolean` writes by the words that it reads: `'false'`, `'no'` and `'off'` are false, and a
  text that it does not know, a list or an object is refused (6122). They were written as true.
- **Breaking:** an entry of the result cache holds the names of the columns once and the rows as lists. Entries of 5.x
  count as absent. Code of your own that reads the store has to follow.
- **Breaking:** `ConnectionException`, `QueryException`, `TransactionException`, `TypeConversionException`,
  `ConfigurationException`, `PlatformException` and `SchemaException` are interfaces that group those classes. A `catch`
  of one of them takes what it took, and the codes stay. Their named constructors are gone: code that throws one, such
  as a type of your own, uses that of the final class
  ([Upgrading from 5.x](README.md#upgrading-from-5x);
  [ADR-017](docs/adr/ADR-017-specification-4-8-1.md)).
- **Breaking:** the family of a failure says who can fix it. A refused statement (6030), a wrong number of parameters
  (6037), an invalid state of a builder (6040), a missing column of a row (6041), no active transaction (6060) and an
  inspector without a database (6102) are `Configuration`, no longer `Runtime`: a second try does not end them. A
  missing table or column (6100, 6101) is no longer `NotFound`.
- **Breaking:** a value that a type cannot write is `UnwritableValueException`, 6122. 6120 is left for a value that it
  cannot read.
- **Breaking:** a `catch` of `ConfigurationException` takes a TLS option that cannot be applied (6021) too.
- `kariricode/contract` ^3.0 is required, and 2.x is no longer accepted. This package used none of the types that 3.0
  removes, so nothing else changes with it. While another package of a project asks for 2.x, Composer keeps the release
  before this one.

### Removed

- **Breaking:** `isNull()` and `isNotNull()` of the expression builder, deprecated in 5.1.0: use `nullCondition()` and
  `notNullCondition()`.
- **Breaking:** `Platform::setTransactionIsolationSql()`, deprecated in 5.1.0: a platform of your own implements
  `transactionIsolationSql()`.
- **Breaking:** the codes 6014, 6061 and 6084 with their named constructors. No release has thrown them.

### Fixed

- `bulkValues()` binds `true` and `false` as booleans, as `values()` does. `false` went out as an empty text: PostgreSQL
  and MySQL refused the row, and SQLite stored the text.
- `setMaxResults()` and `setFirstResult()` refuse a negative number (6040). On SQLite `LIMIT -1` gave every row of the
  table and a negative offset the first ones; the other databases refused the statement.
- `fetchAllAssociativeIndexed()` and `iterateAssociativeIndexed()` keep a column name that is a whole number, such as
  `2024`. It became a count from 0.
- A cached result gives every column of the query, also two with the same name, and the number of its columns when it
  has no row.
- On SQLite the schema inspector lists generated columns, and reports the index of a `UNIQUE` constraint as what it
  is, not as the primary key.
- `$sqlState` of a failed query tells the SQLSTATE also of an error that PDO leaves in `errorInfo()`, such as one among
  the rows of SQLite. It was `'0'`.
- A lost session of PostgreSQL is 6011, so that a retry policy says yes, also with translated messages, in the silent
  modes of PDO and at a `beginTransaction()` after the loss. In the silent modes this holds on MySQL too.
- A row that changed after the first read of the transaction is 6035 on MariaDB 11.6.2 and later, so that a retry
  policy says yes. The server rolls the transaction back with the error 1020, and the caller got 6039.

### Tests

- CI runs the server tests with MySQL 8.4 and MariaDB 11.8 on PHP 8.5, and those of TLS against PostgreSQL and
  MariaDB.

## [5.2.0] — 2026-12-29

### Before you update

This version refuses some inputs that 5.1.1 accepted, because they were a security risk
or gave a wrong value. [ADR-019](docs/adr/ADR-019-inputs-refused-since-5-2.md) lists them
all with their reasons.

These results change without an exception:

- **Query builder:** beside other conditions, one with an `OR` of its own applies as a
  whole, so such a query may give fewer rows and change fewer. One that needs the wider
  meaning says it with `orWhere()`. After `select()`, `addUnion()` gives the rows of its
  query too, without `union()` before it: remove such a call if you want those of the
  `SELECT` only. The SQL of an update or a delete with an alias has an `AS`, which only code
  that compares the text will see.
- **Floats:** a float goes to the server with all its digits, up to 17; it had 14 at
  most. A computed `0.1 + 0.2` is `0.30000000000000004` there, so it no longer equals a
  `DECIMAL` of 0.30 or a text stored before: round it first, or give the amount as text.
  The `decimal` and text types read a float with all its digits too. If php.ini has a
  `serialize_precision` other than -1, `json` writes its floats with other digits than
  before, which only code that compares the text will see.
- **Dates, times and booleans:** `datetimetz` reads an instant that MySQL or MariaDB gives
  with a fraction, as a `DATETIME(6)` column does, in UTC, in which the type writes it.
  5.1.1 read it in the time zone of PHP: if your code corrects the hours, remove that, and
  read a column that holds local time with `datetime`. A `time` with a fraction or an offset
  falls on 1970-01-01, no longer on the current day. `26-11-27` is in 2026, no longer in the
  year 26, and `boolean` reads `f`, `false`, `n`, `no` and `off` as false, no longer as true.
- **Result cache:** delete an entry by the new `DefaultConnection::resultCacheKey()`.
  `CacheProfile::generateCacheKey()` alone is its key only when the profile names one, so
  the query of every other entry runs once more after the update. While a transaction is
  open an entry is read, but none is stored.
- **Reading a cached result:** `iterate*()`, `fetchAllKeyValue()` and
  `fetchAllAssociativeIndexed()` read each row once, from the current row on, as without a
  cache. They gave every row each time, so a second loop over one result now gets nothing,
  without an error: keep the rows of `fetchAllAssociative()` and use those. A float or a
  boolean that is a key in `iterateKeyValue()` comes as text, `true` as `'1'` and `false`
  as `'0'`.
- **Counts on MySQL and MariaDB:** in a transaction, `ROW_COUNT()`, `FOUND_ROWS()` and
  `SHOW WARNINGS` no longer describe a `CALL`, several statements in one or an unbuffered
  result. Read them inside the procedure, or buffer the result.
- **Read/write splitting:** a write through the query builder keeps the reads after it on
  the primary, as `executeStatement()` does. In a worker that keeps the connection, call
  `ensureConnectedToReplica()` between two requests, or its reads stay there.
- **Schema inspector on PostgreSQL:** the columns of an index come in the order of the
  index, no longer in that of the table, and without those of `INCLUDE`. An expression
  such as `lower(email)` is an empty string in its place, as on MySQL and SQLite, and an
  index on an expression alone is in the list too. Do not rebuild such an index from its
  columns: they do not describe it.
- **Schema inspector on SQLite:** a foreign key that names no column, as in
  `REFERENCES parent`, has the columns of the primary key of that table, and none when it
  has no primary key. It had an empty string for each column: remove code that filled them
  in. The list of tables also has those such as `sqlitebrowser`, whose names only begin
  like the ones of SQLite, and a default such as `('a' || 'b')` keeps its outer quotes.
- **Schema inspector on MariaDB:** the default of a column with a backslash, a line break
  or a NUL byte is the text that an `INSERT` stores, as on MySQL. It had the escapes of
  the catalog, `C:\\temp` for `C:\temp`: remove code that undid them.

These connections no longer open:

- **Names of tenants, schemas and databases:** one that the server would take for another
  name is refused (6013): on PostgreSQL a name of more than 63 bytes, and a tenant or
  schema `$user`; on MySQL and MariaDB a name with a character beyond U+FFFF, such as an
  emoji, or a byte that is no UTF-8, and a `database` of more than 192 bytes. If you have
  such a name, open a session with it before you update, run
  `SELECT current_schema(), current_database()`, or `SELECT DATABASE()` on MySQL, and
  configure the names that it answers. When two tenants get the same answer, give each a
  schema or a database of its own first. On PostgreSQL, with a `charset` other than UTF-8,
  each byte of a tenant that is not ASCII counts as three.
- **Tenants:** `TenancyMiddleware` refuses a tenant that is no string, such as a numeric
  id (6013). Null and an empty string still mean no tenant, but then a persistent session
  of MySQL needs a `database` (6013). With `PDO::ATTR_PERSISTENT` each PHP process keeps a
  session for each tenant that it served, so check the connection limit of the server.
- **DSN and parameters:** a raw `#` in the DSN of a server is refused (6016): write it
  `%23` in the user, the password or an option. `database` holds a name only, so
  parameters of the driver no longer fit in it (6013). A `charset` that ends with a line
  break, or is a list in a DSN, is refused (6019).
- **PostgreSQL over TLS:** `sslmode=require` in a DSN no longer reaches a server
  without TLS, and `verify-full` needs the authority in `tls_ca_file` or
  `sslrootcert`. Both use TLS where Kerberos encryption is there too, unless the
  DSN says `gssencmode=require`. `sslpassword`, the option of another client, such as
  `useSSL`, and a request for TLS on a Unix socket are refused (6021).
- **MySQL over TLS:** a DSN with `sslmode`, `useSSL`, `ssl_ca` or the like is refused
  (6021), and so is `ATTR_SSL_VERIFY_SERVER_CERT` alone. Use `tls_ca_file`.

These exceptions are new:

- **Transactions:** a callback that catches a deadlock, a lost session or another
  failure that ended the transaction gets `TransactionException` 6060 from its next
  statement, and so does the code after DDL in a MySQL or MariaDB transaction. On
  PostgreSQL, `commit()` is refused (6062) after a caught error that undid earlier
  statements, one of `lastInsertId()` too: put the part that may fail in a
  `transactional()` of its own.
- **Lost sessions:** a session that PostgreSQL closed, or MySQL 8 because it was idle,
  is `ConnectionException` 6011; it was `QueryException` 6039.
  `TransientFailureRetryPolicy` says to try again after it: open a new connection
  first, and when `commit()` failed with it, check whether the transaction is stored.
- **Silent errors:** a failure is an exception in every `PDO::ATTR_ERRMODE`. In the modes
  that throw nothing it looked like an empty result, or like success.
- **Dates and times:** a day, an hour or a second that does not exist, the zero date of
  MySQL (`0000-00-00`), a `TIME` that is negative or above 24 hours, and a text that does
  not say the whole day, or the hour of a `time`, are refused (6120). So are `24:00:00`
  after a date and an ordinal date such as `2026-331`, which 5.1.1 read and none of the
  databases writes. Read such a column with the `string` type.
- **Other types:** `integer`, `smallint` and `ResultRow::int()` refuse a number beyond the
  range of PHP (6120): read it with the `bigint` type, which returns text. `float` refuses
  one beyond its range, `decimal` and `bigint` a text that is no number, an empty one too,
  and `boolean`, when it reads, a word that it does not know. `json` and `dateinterval`
  throw `TypeConversionException` (6120) instead of an exception of PHP, and so do the types
  of dates for a text that 5.1.1 could not read either, such as `infinity` of PostgreSQL.
- **Cached results:** `iterateKeyValue()` refuses a NULL key (6120), as it does without a
  cache.

### Security

- The package declares ASVS 5.0 level 2; it declared level 1.
  [SECURITY.md](SECURITY.md) goes through each requirement of levels 1 and 2.
- A condition of the query builder applies as a whole. The conditions beside one with an
  `OR` of its own limited only a part of it, so a query could reach rows of another
  tenant or owner. That holds for the `WHERE` of a select, an update and a delete, for
  `having()` with `andHaving()`, and for the groups of `ExpressionBuilder`. Such a
  condition gets parentheses now; the SQL of other queries does not change
  ([ADR-009](docs/adr/ADR-009-sql-query-builder-in-dbal.md)).
- A session opens the schema and the database that it was given by name, or none. A name
  that the server would take for another one is refused before anything is sent, and an
  open session keeps its schema
  ([SPEC-001 §3.3](docs/spec/SPEC-001-database-abstraction-layer.md#33-names-that-choose-the-data)).
- With `TenancyMiddleware` a persistent session belongs to one tenant. One that opens
  without a tenant goes back to the configured schema or database
  ([ADR-002](docs/adr/ADR-002-middleware-decoration-pipeline.md)).
- A cached result stays with the server, database, user, charset and tenant that it
  was read for ([ADR-010](docs/adr/ADR-010-result-cache.md)).
- A DSN that asks for TLS gets it or is refused, and with `tlsCaFile` the server is
  verified against that authority only, whatever php.ini names. A persistent MySQL session
  over TLS is never one that was opened in plain text
  ([ADR-018](docs/adr/ADR-018-verified-tls.md)).
- A DSN stays out of stack traces, and the dump of a `ConnectionRegistry` shows the
  names of its connections only.

### Added

- `ConnectionParams::$tlsCaFile`, or `tls_ca_file` in a DSN: the authority that signed
  the server's certificate. With it a server driver connects only over TLS, to a
  server that the authority signed for the configured host.
- `UnusableTlsOptionException` (6021, family `Configuration`), with the option in
  `$option`.
- `DefaultConnection::resultCacheKey()`, the key under which `executeCacheQuery()`
  stores a result, to delete it after a write.
- `TenancyMiddleware::schema()`, and an optional `$scope` of
  `CacheProfile::generateCacheKey()`.
- `LoggingMiddleware` logs a failed connect at error level, with the exception.

### Changed

- `composer.json` requires `ext-pdo`, which every driver needs.
- `devkit.lock` stays out of the installed package.
- `composer security` also runs the tests of what must be refused, group
  `fail-closed`.
- SPEC-001 describes the source as it is, with the DSN options that each driver reads.
- The package declares KaririCode Specification 4.11.0 (`extra.kariricode.spec`), and its quality
  record is [QD-V4110-COMPLIANCE](docs/quality/QD-V4110-COMPLIANCE.md). CI runs the gates with
  KaririCode DevKit 1.15.0, pinned by version and SHA-256.

### Fixed

- After a failure, the transaction of the caller is intact or nothing of it is stored,
  also when the server ends it itself, or when the failure comes with the rows of an
  unbuffered result or after the first result of a procedure. `transactional()` throws the
  first failure, the level is 0, and nothing runs until each open boundary is ended
  ([ADR-005](docs/adr/ADR-005-savepoint-based-nested-transactions.md)).
- A refused begin or savepoint leaves the level as it was, and a listener that throws
  neither leaves a transaction open nor rolls back the caller's.
- A date of PostgreSQL before our era or after the year 9999 is read as written, a `time`
  with a fraction or an offset falls on 1970-01-01 like any other, and an instant of MySQL,
  which has no offset, is in UTC with a fraction too. `26-11-27` is in 2026; it was in the
  year 26.
- `boolean` reads `f` and `false` as false. The message of a refused value does not repeat
  it ([ADR-007](docs/adr/ADR-007-type-registry-extensible.md)).
- A float keeps its digits, whatever `precision` and `serialize_precision` are in
  php.ini: 1234567890123.45 was stored as 1234567890123.4. That goes for one bound as
  text, for the text that a type, `ResultRow::string()` or an array key makes of it, and
  for the key of a cached result.
- The `dateinterval` type reads every interval that it writes. Since 4.4.0 one with a
  negative part, such as `\DateInterval::createFromDateString('-1 day')`, was stored but
  could not be read back. The stored text was right, so those rows are read now.
- The `json` type writes a float with the digits that it needs, whatever
  `serialize_precision` is. Since 4.4.0 it followed that setting: 14 cut 1234567890123.45 to
  1234567890123.4, and 17, which an old php.ini may have, made 19.9 a 19.899999999999999.
- A statement given another number of parameters than it has placeholders is
  `QueryException` 6037, and is not tried again. SQLite reads a missing one as NULL.
- An empty `database` on PostgreSQL opens the database named after the user.
- A beta or a release candidate of PostgreSQL, such as `18beta1`, has its version. Since
  4.4.0 it was version 0, so `supportsJsonOperations()` said no.
- Two SQLite databases in memory share no cached result.
- A write through the query builder of a `ReadWriteConnection` counts as a write. Since
  4.4.0 a replica could answer the next read without it
  ([ADR-006](docs/adr/ADR-006-read-write-connection-splitting.md)).
- `PostgreSqlSchemaInspector::listTableIndexes()` gives the columns in the order of the
  index. Since 4.4.0 they came in the order of the table, so an index on `(state, id)` read
  as `(id, state)`, a column of `INCLUDE` looked like a part of the key, and an index on an
  expression alone was missing.
- A cached result has one cursor, as the result of a query has. Since 4.4.0 `iterate*()`,
  `fetchAllKeyValue()` and `fetchAllAssociativeIndexed()` started again at the first row,
  so a cache could make a loop see a row twice. `iterateKeyValue()` gives the keys that it
  gives without a cache: a float or a boolean as text, and a NULL is refused (6120).
- An alias in `update()` and `delete()` of the query builder works on SQLite, which
  refused the statement since 4.4.0: it wants an `AS` there. MySQL before 8.0.16 and
  MariaDB before 11.6 have no alias in a `DELETE` of one table and still refuse it.
- `addUnion()` of the query builder adds to the `SELECT` of the builder, or begins the union
  when there is none. Since 4.4.0 it did nothing without `union()`, and without `select()`
  the query was no SQL at all. A `select('1')` without `from()` runs as well: its `FROM` had
  no table.
- `SqliteSchemaInspector` gives a foreign key that names no column the columns of the
  primary key that it refers to, in their order; since 4.4.0 they were empty strings. A
  table such as `sqlitebrowser` is in the list: only names that begin with `sqlite_` belong
  to SQLite. A default that is an expression between two texts, `'a' || 'b'`, stays as it
  is written; it was read as one text, `a' || 'b`.
- `MySqlSchemaInspector` reads the escapes in which MariaDB writes the default of a column.
  Since 4.4.0 a backslash came twice, and a line break as `\n`.

### Documentation

- [ADR-019](docs/adr/ADR-019-inputs-refused-since-5-2.md) names the inputs that this
  version refuses. That is an exception of this package to its promise in *Compatibility*;
  Specification 4.11.0 §32.3 has none.
- [SECURITY.md](SECURITY.md#what-it-accepts) says where the name of a tenant has to
  come from, and which names the application checks itself.
- `LoggingMiddleware` and `ProfilingMiddleware` say that a statement that fails leaves no
  record: log its exception, or listen to `ConnectionError`. ADR-006 has an erratum: how a
  replica is chosen cannot be configured.
- The README opens with what the library is for, its use cases and a table to choose the
  database (Specification 4.11.0 §17.2). *Limits* names more of what it does not do, and
  *Ecosystem* the packages that use it.

## [5.1.1] — 2026-12-21

### Changed

- [SECURITY.md](SECURITY.md) says what the policy covers and what stays with the
  application, how to report without real data and to which address, and that it
  promises no service level or warranty. The code is that of 5.1.0.

## [5.1.0] — 2026-12-17

The package declares KaririCode Specification 4.8.1. Its failures keep their
data typed and a missing schema object reads as a fault of the setup, two
names stop contradicting their declarations, and two instruction lanes keep
the speed of a query and of the query builder
([ADR-017](docs/adr/ADR-017-specification-4-8-1.md)).

### Added

- `PlatformException::$feature`, `TypeConversionException::$phpType` and
  `$dbType`, set by their named constructors.
- `ExpressionBuilder::nullCondition()` and `notNullCondition()`.
- Instruction lanes `database-query` and `database-builder`, counted with
  OPcache with and without the JIT, their baseline in
  `tools/quality/devkit-instructions.json` and `composer perf-cachegrind`
  (§13.4, E-078).
- `tests/Conformance/ExceptionShapeTest.php` (§8.4 and the names of §18, with
  what 6.0.0 completes listed) and `TestNamesTest.php` (§19.8); ADR-017;
  QD-V480.

### Changed

- `SchemaException` implements `Configuration`: the application's code or its
  migrations name the table and the column (Specification 4.8.1 §8.4, E-076).
  It keeps `NotFound` until 6.0.0; `Category::of()` reads `Configuration`
  first, so an edge answers a missing table as a fault of the server.
- Each inline `@var` names the tool limitation it works around (E-077).
- The comments of `src/` and `tests/` are in English (§17.5).
- The 156 tests carry `#[Test]` and are named by behaviour, without the
  `test` prefix (§19.8).
- `extra.kariricode.spec` is 4.8.1; the README carries the Spec badge; CI
  installs the kcode 1.9.0 PHAR pinned by its SHA-256.

### Deprecated

- `ExpressionBuilder::isNull()` and `isNotNull()`, replaced by
  `nullCondition()` and `notNullCondition()`; `Platform::setTransactionIsolationSql()`,
  renamed `transactionIsolationSql()` in 6.0.0, when each failure also gets a
  class of its own and the family of who can fix it. **Upgrade note:** catch
  `Configuration` where you caught `NotFound` for a missing table or column.

## [5.0.0] — 2026-12-16

The folders of `src/` follow the project structure of the KaririCode
Specification (§31). No behaviour changes: the moved classes keep their
names and their code, and only their namespaces change.

### Changed

- **Breaking:** only the roles of §31 stay at the top of `src/`
  (`Contract`, `ValueObject`, `Core`, `Configuration`, `Exception`,
  `Event`, `Integration`, `Provider`, plus `Enum` and `Attribute`); the
  folders of the domain move under `Core/`. Update the imports:

  | 4.x | 5.0 |
  |---|---|
  | `KaririCode\Database\Cache\` | `KaririCode\Database\Core\Cache\` |
  | `KaririCode\Database\Connection\` | `KaririCode\Database\Core\Connection\` |
  | `KaririCode\Database\Driver\` | `KaririCode\Database\Core\Driver\` |
  | `KaririCode\Database\Middleware\` | `KaririCode\Database\Core\Middleware\` |
  | `KaririCode\Database\Platform\` | `KaririCode\Database\Core\Platform\` |
  | `KaririCode\Database\Query\` | `KaririCode\Database\Core\Query\` |
  | `KaririCode\Database\Resilience\` | `KaririCode\Database\Core\Resilience\` |
  | `KaririCode\Database\Schema\` | `KaririCode\Database\Core\Schema\` |
  | `KaririCode\Database\Type\` | `KaririCode\Database\Core\Type\` |

- The lock moves to kariricode/contract 2.16.0.

### Added

- `tests/Conformance/ProjectStructureTest.php` keeps the folders of
  `src/` and `tests/` to §31, and `NamedArgumentsTest.php` keeps the calls
  to §30, on every run.

## [4.4.1] — 2026-12-16

Declares KaririCode Specification 4.6.0. Nothing in the public API is
added, removed or renamed.

### Changed

- `composer.json` declares KaririCode Specification 4.6.0
  (`extra.kariricode.spec`), and `docs/quality/QD-V460-COMPLIANCE.md`
  records the gates it asks for.
- Every public type carries one tier of Specification §32.3 (`@api` or
  `@internal`); the README gains the Compatibility and Limits sections.
- The PHP examples of the README run in CI (`kcode docs:examples:run`).
- CI runs KaririCode Devkit 1.8.0 with the Specification 4.6 gates
  (`spec:check`, `perf:audit`), installs kcode with a verified checksum
  and pins every action by commit SHA.
- The README follows the KaririCode layout, with one license line.
- The composer scripts run kcode's shared checks (complexity, secret scan
  with its self-test, SBOM) in place of the copies under `tools/`.
- `SECURITY.md` maps the package to OWASP ASVS 5.0.

## [4.4.0] — 2026-11-27

First published version. The code is the 4.4.0 reviewed on 2026-10-04, never tagged then. Running it against PostgreSQL 16 and MariaDB 10.11 for the first time, and raising the mutation score, found the bugs fixed below; the toolchain, the server suites and the documentation were added when it was imported.

### Fixed

- Driver errors reached callers as raw `PDOException`: the exception converters of ADR-004 existed, but no driver called them. `PdoConnection`, `PdoStatement` and `PdoResult` now convert every error of prepare, exec, execute, fetch, the transaction calls and `lastInsertId()`, so a duplicate key is `QueryException` 6032 on every vendor (ADR-004, Amendment).
- A refused connection was always `ConnectionException` 6010. Wrong credentials are now `ConfigurationException` 6012 and an unknown database 6013 (MySQL 1044, 1045, 1049; PostgreSQL by the server message, since libpq reports 08006 for all), so `RetryMiddleware` no longer retries them.
- PostgreSQL connections failed with the default charset: `SET NAMES 'utf8mb4'` is not a PostgreSQL encoding. utf8mb4 and utf8 are sent as UTF8.
- `ping()` ran `SELECT 1` through `exec()`, which leaves the result pending on MySQL: the next query on the connection failed with error 2014.
- On MariaDB `advisoryLock()` always failed: `GET_LOCK(name, -1)` returns NULL there (MySQL reads -1 as no timeout). The wait is now one year, on both servers.
- `setTransactionIsolation()` on MySQL applied to the next transaction only, while `transactionIsolation()` kept reporting the level; it now sets the session level, as on PostgreSQL.
- `fetchAll()` of pdo_sqlite returns the rows read before an error without throwing; `fetchAllAssociative()` and the other eager reads handed back a partial result as if complete. The error is now converted.
- A bulk insert took its columns from the first row only, so a column present only in later rows was dropped without notice. The columns are the union of every row's, missing values are NULL.
- An upsert whose columns were all conflict columns produced invalid SQL on every platform; it now keeps the existing row (`DO NOTHING`, or `col = col` on MySQL).
- `DsnParser` could not read SQLite DSNs with slashes (`parse_url()` rejects `sqlite:///path`), and stripped every leading slash of a path. `sqlite:////var/app.db` is absolute, `sqlite:///app.db` relative, `sqlite:///:memory:` in memory; a server DSN with an empty host (`mysql:///shop`) means localhost.
- `DateTimeTzType` wrote the offset into a MySQL or MariaDB DATETIME, which MariaDB rejects; the instant is written and read in UTC there. `DateIntervalType` lost the sign of a negative interval, and on PostgreSQL could not read back the INTERVAL it declared; it stores the ISO 8601 duration in VARCHAR(255) everywhere.
- Column defaults read differently per server: MariaDB quotes literals and reports a missing default as the text NULL, PostgreSQL appends a cast (`'open'::character varying`), SQLite returns the DDL text. All three inspectors return the literal bare and no default as null.
- The PostgreSQL inspector looked in `public` when no schema was given, so after `TenancyMiddleware` it read the wrong schema; it now uses `current_schema()`. It also listed a composite foreign key once per column pair (x, x, y, y against a, b, a, b): `constraint_column_usage` has no position, and the columns are now paired through `position_in_unique_constraint`.
- `ConnectionEstablished` was never dispatched; `ConnectionFactory` now dispatches it, with the registry name, and `ConnectionError` when a connect fails (ADR-013, Amendment).
- `driverOptions` were merged into the defaults with the spread operator in `PdoSqliteDriver`, `PdoMySqlDriver` and `PdoPgSqlDriver`. The spread renumbers integer keys, so every user option landed on another PDO attribute and the default it meant to replace stayed: on SQLite a fetch mode given by the user became `ATTR_EMULATE_PREPARES`, on MySQL and PostgreSQL `ATTR_DEFAULT_STR_PARAM`. The arrays are now merged with `array_replace()`, which keeps the keys.
- `SqlQueryBuilder::values()` wrote the `?` placeholders of the INSERT but never bound the values, so SQLite stored NULL in every column. The values are now the positional parameters of those placeholders.
- An unknown driver name failed with a `ValueError` from the enum; it is `ConfigurationException::unknownDriver()` (6020).
- The MySQL charset went into the DSN unchecked; like PostgreSQL, it may hold only letters, digits, `-` and `_` (6019).

### Changed

- `ConnectionFactory::createConnection()` takes the connection name as an optional second argument (`'default'`); `ConnectionRegistry` passes its own.
- `PdoConnection`, `PdoStatement` and `PdoResult` take the driver's `ExceptionConverter`; `AbstractExceptionConverter::convertConnectFailure()` converts connect errors.
- SQLite busy and locked errors (result codes 5 and 6) are lock timeouts (6036), which the retry policy treats as transient.

### Added

- Server suites in `tests/Integration/Server` for PostgreSQL and MySQL or MariaDB, run when `KARIRICODE_DATABASE_PGSQL_URL` or `KARIRICODE_DATABASE_MYSQL_URL` holds a DSN, and in CI against PostgreSQL 16 and MariaDB 10.11 service containers pinned by digest: refused connections, vendor errors, savepoints, session isolation, advisory locks between two sessions, upserts, the catalog readers, tenancy, and every built-in type in a server column. The type round trip also runs on SQLite.
- Tests that pin the vendor-code and SQLSTATE tables, retry classification and backoff, version comparison, scalar conversion, value-object defaults, SQLite quoting, version thresholds and schema inspection, connection logging, events, cache, transactions, savepoints, read/write routing, the exact SQL of the query builder, and every conversion path of the PDO wrappers.
- Docblocks with the five criteria of §17 on all 92 types, enforced by `SpecRulesTest` (QD-V433).

### Toolchain

- Imported into KaririCode-PHP/database. The toolchain comes from KaririCode Devkit, pinned in `devkit.php`, and runs the root configs (ADR-016): `require-dev` and the unused PHPMD are gone, `composer.lock` holds the runtime only (kariricode/contract 2.12.0, psr/event-dispatcher, psr/log, psr/simple-cache), and `composer security` also audits the toolchain. CI installs kcode 1.2.1 by version and SHA-256.
- CI starts PostgreSQL 16 and MariaDB 10.11 for the server suites.
- Mutation: MSI 87% (1409 mutants with the server suites: 1210 killed, 15 errors, 2 time-outs, 182 escaped), up from 60% on the first run. `composer infection` applies the 80% of §19.4 set in `infection.json5`; the floor of 60 is gone (ADR-016, Amendment).

### Reviewed on 2026-10-04

Static analysis closes: PHPStan level max and Psalm errorLevel 1 report 0 (were 329 and 172). Breaking behaviour ships as a minor version.

### Changed — breaking (behaviour)
- Type converters go through `Type\ScalarValue`: a value that cannot be represented throws `TypeConversionException` (6120) instead of being coerced. `(int) 'abc'` used to be 0 and `'12.5'` read as an integer was truncated.
- Catalog rows are read through `ValueObject\ResultRow`; a missing column throws `QueryException::missingColumn()` (6041) instead of reading as `''` or `0`. A NULL read through a non-nullable accessor still becomes `''`, `0` or `false`. Every column the MySQL and PostgreSQL inspectors read was checked against their SELECT lists.

### Security
- `SqliteSchemaInspector` bound the table name to `pragma_*()` table-valued functions instead of interpolating it into `PRAGMA table_info(...)`; an injection attempt is now just an unknown table (tested).

### Added
- Array value types declared on every contract and implementation; `ScalarValue` and `ResultRow`.
- Tests: strict scalar conversion (accept/reject tables, no echoed value), `ResultRow`, type converters, SQLite schema inspector. 71 tests, 1620 assertions.

## [4.3.0] — 2026-10-04

Migration to Spec V4.3.3 and kariricode/contract 2.11 (ADR-015). Breaking changes ship as a minor version (no installable release yet).

### Changed — breaking
- `DatabaseException` is a marker interface; every exception implements one contract family, has a private constructor and a `[DB_nnnn]` message that echoes no SQL, driver text, DSN or value. New `ConfigurationException` takes `authenticationFailed`, `databaseNotFound`, `invalidDsn`, `unknownDsnScheme`, `unknownType` (codes kept) and the new `connectionNotConfigured` (6018) and `invalidCharset` (6019). `introspectionFailed` (6102) moved to `QueryException`. Factories no longer take a reason string.
- PSR ports: `ConnectionFactory`/`DefaultConnection` take `Psr\EventDispatcher\EventDispatcherInterface`; `CacheProfile`/`DefaultConnection` take `Psr\SimpleCache\CacheInterface`; `LoggingMiddleware` takes `Psr\Log\LoggerInterface`.
- `RetryMiddleware` takes `Contract\Resilience\RetryPolicy` (default `Resilience\TransientFailureRetryPolicy`: 3 attempts in total, full jitter).
- `Platform::getReleaseAdvisoryLockSql()` joins the contract.
- Removed: `Bridge\LoggingBridge`, `Bridge\EventDispatcherBridge`, `Bridge\ObservabilityBridge`.
- `composer.json`: `extra.kariricode` replaces `extra.arfa`; ARFA level 1.

### Fixed
- MySQL error 1049 passed the SQL as the database name.
- Unknown driver errors were reported as syntax errors; now `QueryException::executeFailed()` (6039).
- MySQL unique, foreign-key and not-null violations were reported as a generic constraint violation (SQLSTATE 23000 was consulted first).
- An advisory lock that was not acquired raised "feature not supported"; now `TransactionException::advisoryLockNotAcquired()` (6063).
- `LoggingMiddleware` logged parameter values; it now logs the count.
- The password parameter of `ConnectionParams` carries `#[\SensitiveParameter]`.

### Added
- Test suite inside the package: 45 tests (integration on SQLite, unit, conformance).
- Gate tooling, `tools/complexity.php`, `tools/secret-scan.php`, `tools/sbom.php`, CI pinned by commit SHA, LICENSE, CONTRIBUTING, SECURITY.

## [4.2.0] — 2026-10-04

Names and accessors follow Spec V4.3.3 §16 and §18 (ADR-014). Breaking changes ship as a minor version (no installable release yet). Rename map in ADR-014.

### Changed — breaking
- `ConnectionManager` → `ConnectionRegistry`; `getDefault()`/`getNames()` → `defaultConnection()`/`names()`.
- `Connection::getPlatform()` → `$platform` and `Platform::getVersion()` → `$version`, as `{ get; }` properties.
- The remaining zero-argument getters become noun-named query methods: `sql()`, `parameters()`, `parameterTypes()`, `nativeConnection()`, `transactionNestingLevel()`, `transactionIsolation()`, `currentTimestampSql()`, `maxPlaceholders()`, `driverType()`, `profiles()`.

### Security
- `DsnParser` echoed the whole DSN, including the password, in `InvalidArgumentException` messages. It now throws `ConnectionException::invalidDsn()` (6016) and `ConnectionException::unknownDsnScheme()` (6017), which name no input (Spec V4.3.3 E-047; CWE-532).

## [4.0.0] — 2026-03-08

### Added

- Two-layer Driver/Connection architecture (ADR-001)
- Middleware decoration pipeline with required ordering (ADR-002)
- Platform dialect abstraction — MySQL, PostgreSQL, SQLite (ADR-003)
- Savepoint-based nested transactions (ADR-005)
- Read/write connection splitting with sticky mode (ADR-006)
- SQL query builder — entity-agnostic, dialect-aware (ADR-009)
- Result cache with PSR-6 integration (ADR-010, GAP-DB-01)
- DSN parser for URL-based configuration (ADR-011, GAP-DB-03)
- Bulk insert with platform-aware auto-chunking (ADR-012, GAP-DB-05)
- Connection lifecycle events (ADR-013, GAP-DB-07)
- Semantic exception conversion — 25 factories, range DB-6000–6199 (ADR-004)
- Advisory lock convenience API (ISSUE-009)
- Transaction isolation level control (GAP-DB-04)
- Generator-backed lazy iteration on Result (ISSUE-002)
- Schema inspector with optional schema qualification (ISSUE-008)
- Type system with 13 built-in converters + custom registration (ADR-007)
- Health check / ping on Connection and ConnectionManager (GAP-CROSS-01)
- PHP 8.4 PDO subclasses (Pdo\Mysql, Pdo\Pgsql) (GAP-DB-08)
- Version-aware platforms with PlatformVersion VO (GAP-DB-02)
- DataStoreEvent marker interface shared with kariricode/nosql (GAP-CROSS-02)
