# Security Policy

## Policy boundaries

This policy covers official KaririCode releases and this repository's
published material. An upstream flaw is in scope even if first found in a
downstream application. Use synthetic data in reports; do not send credentials,
customer data, or production dumps.

Application teams review their integrations and operate their own deployments.
This policy does not offer incident response for third-party systems, a fixed
service level, or any additional warranty. It does not change the applicable
license, separate written agreements, or rights and obligations under
applicable law. This policy is not permission to test any system.

## Supported versions

| Version | Supported |
|---|---|
| 5.x | yes |
| < 5.0 | no |

## Reporting a vulnerability

Report it privately through GitHub's
[security advisories](https://github.com/KaririCode-PHP/database/security/advisories/new),
or by e-mail to [security@kariricode.org](mailto:security@kariricode.org).
Please do not open a public issue. Give the affected version, the impact and a
minimal reproduction with synthetic data. Reports follow KaririCode
Specification §24.6: acknowledged within 7 calendar days, triaged within 14,
fixed in private and disclosed with the reporter.

## Dependency remediation

These times start when a vulnerability is confirmed to apply to this package.
They cover `composer.lock`, `devkit.lock`, their transitive packages and the
tools that build and check a release.

| Risk | Fixed or replaced within |
|---|---|
| Critical, or exploited | 7 days |
| High | 30 days |
| Medium | 90 days |
| Low | 180 days |

They are targets, not guarantees. A shorter time wins when an incident, a
stricter policy or the law sets one.

## Threat model

The package carries an application's statements to a database and brings the
rows back.

- **Assets:** the values and the rows, the password of the account, the state
  of a transaction, the tenant of a session and the cached rows.
- **Actors:** users who send values through the application, the tenants of one
  application, whoever is on the network between it and the server, and whoever
  reads its logs, its dumps or its cache.
- **Trust boundaries:** from the application to the package, where its SQL and
  its configuration are trusted and the values that it binds are not; from the
  package to the server, over the network; from the package to the cache, the
  logger and the listeners of its events.

The threats are hypotheses drawn from these boundaries, not findings.

| Threat | Defence | Left to the application | ASVS 5.0 |
|---|---|---|---|
| SQL injection through a value | a value given as a parameter is bound apart from the SQL, by a native prepared statement | SQL text, names of tables and columns, sort directions and the value given to `set()` of the query builder: written in code, or a placeholder | V1.2.4 |
| A database or tenant name that adds SQL or connection parameters | it is sent as one value, quoted, or refused (6013) | `host`, which chooses the server, comes from configuration | V1.3.3 |
| A listener on the network, or another server in place of the configured one | with `tlsCaFile` the session is encrypted and the server verified, or it does not open; a TLS option is applied or refused (6021), never dropped | set it for every server that is not on the same machine; the default does not verify | V12.3.1, V12.3.2, V12.3.4 |
| The password in a dump, a stack trace, a message or a log | masked by `var_dump()` and `print_r()`, left out of traces, never in a message or a log record | a secret manager, and rotation | V13.3.1, V16.2.5, V16.5.1 |
| One tenant reading the rows of another | each session opens in its tenant's schema or database, or not at all when the server would take the name for another, and a persistent one belongs to one tenant; a cached result stays with its server, database, user and tenant; a condition of the query builder applies as a whole beside the one that names the tenant | grants on the server: the schema is routing, not permission; where tenants share a table, the condition that names the tenant | V8.4.1 |
| A false entry in the cache | an entry that is not a list of rows is a miss, and nothing is unserialized | a store that only the application writes | V1.5.2 |
| Half of an operation after a failure | `transactional()` stores every write or none; when the server ends the transaction by itself, nothing runs until the caller has ended it too | put the whole operation in one transaction, without DDL on MySQL and MariaDB | V2.3.3, V16.5.3 |
| A value that changes on the way | an integer beyond the range of PHP, a date that does not exist and a text that is no value of its type are refused (6120 when read, 6122 when written); a float is sent with all its digits | the `bigint` type for unsigned 64-bit columns | V1.4.2 |
| Exhausted connections, memory or time | bounded retries, chunks and row-by-row reading | the limits of [What costs time or memory](#what-costs-time-or-memory) | V15.1.3, V15.2.2 |
| A tampered or vulnerable dependency or tool | locks that name each commit, audits, actions pinned by commit, a verified DevKit, signed tags | its own locks and audits | V15.1.1, V15.1.2, V15.2.1 |

Out of scope, by design:

- Authorization. The package runs what the application asks; who may read or
  change a row is decided by the application and by the grants on the server.
- The server: its TLS versions and certificate, accounts, encryption at rest,
  backups and limits.
- The store behind PSR-16, the logger behind PSR-3 and the secrets behind the
  configuration.

## What it connects to

To the server, or the SQLite file, that `ConnectionParams` or the DSN names,
and to nothing else: no telemetry, no update check, no redirect. `host`,
`port`, the path of an SQLite file and `tlsCaFile` are configuration. Whoever
sets them chooses the server or the file, so they never come from a request.

## What it accepts

| Input | Rule | Otherwise |
|---|---|---|
| DSN | a URI whose scheme is `mysql`, `mariadb`, `pgsql`, `postgres`, `postgresql`, `sqlite`, a `pdo_*` name or an alias given to `DsnParser`; user, password, options and SQLite path are percent-decoded once, the database name of a server is taken as written; a raw `#` in the DSN of a server is refused | 6016, 6017 |
| Driver | `pdo_mysql`, `pdo_pgsql` or `pdo_sqlite` | 6020 |
| Database name | any name that the driver can carry and the server takes whole: no NUL byte; on PostgreSQL no `;`, `user=` or `password=`, and at most 63 bytes; on MySQL and MariaDB at most 192 bytes of UTF-8 and no character beyond U+FFFF, such as an emoji | 6013 |
| Tenant of `TenancyMiddleware` | a string; on PostgreSQL of at most 63 bytes and not `$user`; on MySQL and MariaDB of UTF-8, without a character beyond U+FFFF; null and an empty one mean no tenant, and then a persistent session of MySQL needs a `database` | 6013 |
| Schema of `getSetSchemaPathSql()` and `SchemaInspector` | on PostgreSQL at most 63 bytes, and for the first one not `$user`; for the first one on MySQL and MariaDB no character beyond U+FFFF | 6013 |
| Charset | letters, digits, `_` and `-` | 6019 |
| TLS options and `tlsCaFile` | an option that the driver can apply, a file that it can read and, on PostgreSQL, a host that is a name, an address or a list of them, not a Unix socket | 6021 |
| Other options of a DSN | any name: no driver reads them, so `mode=ro` or `connect_timeout` changes nothing; use `driverOptions` | — |
| Parameters of a statement | as many as its placeholders; SQLite reads a missing one as NULL | 6037 |
| Values that a type converts | the form of the type: an integer within the range of PHP, a number, a day and an hour that exist, also in another spelling that PHP reads, a duration, JSON; the text of a `uuid` is not checked, PostgreSQL does that | 6120 when read, 6122 when written |

Names of tables and columns, SQL text, sort directions and the value given to
`set()` of the query builder are not checked: they are code.

The name of a tenant chooses the data, so take it from your own list of tenants,
never from the text of a request. The names of tables are yours to check: one that is
made of a tenant's name has to fit in 63 bytes on PostgreSQL too, and on MySQL it can
have no character beyond U+FFFF, such as an emoji
([SPEC-001 §3.3](docs/spec/SPEC-001-database-abstraction-layer.md#33-names-that-choose-the-data)).

## What costs time or memory

| Operation | Cost | Limit |
|---|---|---|
| Opening a connection | up to 30 s in PDO, for each of the 3 attempts of `RetryMiddleware`, which wait at most 2 s in between | `PDO::ATTR_TIMEOUT` in `driverOptions`, and fewer attempts where a client waits |
| Persistent sessions with `TenancyMiddleware` | one session for each tenant in each PHP process, until the process ends | the connection limit of the server and of the account; no `PDO::ATTR_PERSISTENT` where there are many tenants |
| A statement | no limit of its own | `statement_timeout` on PostgreSQL, `max_execution_time` on MySQL, `max_statement_time` on MariaDB, for the application's account |
| `advisoryLock()` | waits until the lock is free | `tryAdvisoryLock()` where a client waits |
| `fetchAll…()` and `executeCacheQuery()` | every row in memory | a `LIMIT` |
| `iterate…()` | one row at a time, but the driver keeps the whole result | a `LIMIT`, or `Pdo\Mysql::ATTR_USE_BUFFERED_QUERY` set to false |
| `bulkValues()` | one statement for each limit of placeholders of the platform | large imports outside a request |
| `SchemaInspector` | queries on the catalog | at deployment, not in a request |
| `ProfilingMiddleware` | keeps each statement that ran until `reset()` | development only |

The key of an advisory lock is shared by every user of the server on MySQL and
of the database on PostgreSQL: derive it from the tenant and the resource. On
PostgreSQL the lock ends with the transaction, so it has to be taken inside one.

## What it logs

Nothing by itself. Each part below is one that the application adds.

| Part | Record | Holds |
|---|---|---|
| `LoggingMiddleware` | `info`, "Database connection established." | driver, host, port, database, duration |
| `LoggingMiddleware` | `error`, "Database connection failed." | the same and the exception; a refused certificate arrives here |
| `LoggingMiddleware` | `debug`, "Statement executed." | SQL text, number of parameters, duration; a statement that fails has no record here |
| `ProfilingMiddleware` | in memory, until `reset()` | SQL text, duration, rows; a connection binds its values one by one, so they are left out, unlike those given to `execute()` of a driver's own statement |
| PSR-14 dispatcher | `QueryExecuted`, and `ConnectionError` for a failed statement or connect | SQL text and **the values** |

No record holds the password. A value written into the SQL text is logged with
it, so bind it. A failure reaches the application as an exception: its message
has a code and no SQL, value or user name, and `getPrevious()` keeps the driver's
own text, which may have them. Where the records go, who reads them and for how
long they are kept is the configuration of the logger.

## ASVS 5.0 requirement map

The package declares level 2, which KaririCode Specification §22 asks of it.
ASVS verifies applications, so the map goes through every requirement of levels
1 and 2 and says what this package does about it, which test shows that, and
what is left to the application or its deployment. Requirement texts:
[OWASP ASVS 5.0.0](https://github.com/OWASP/ASVS/tree/v5.0.0_release/5.0/en).

### Verified in this package

| Requirement | Level | What the package does | Left to the application | Evidence |
|---|---|---|---|---|
| V1.1.1 decode once | 2 | the user, the password, the options and the path of an SQLite file are decoded once, after the DSN is split and before a check; the database name of a server is taken as written | percent-encode those parts of a DSN, `#` as `%23` and `+` as `%2B` | `DsnParserTest::eachPartIsDecodedOnce`, `DsnParserTest::aPlusSignIsPercentEncoded` |
| V1.1.2 encode last | 2 | values are bound by the server's own prepared statements; a name is quoted where the statement or the driver's string is written | — | `ServerTestCase::driverOptionsReplaceTheDefaultsAndPreparesAreNative`, `PlatformAndSchemaTest::identifiersDoubleTheirQuotes`, `ServerTestCase::ADatabaseNameAddsNoConnectionParameter` |
| V1.2.4 SQL injection | 1 | a value is a bound parameter in `executeQuery()`, `insert()`, `update()`, `delete()`, and in `values()`, `bulkValues()`, `setParameter()` and `createNamedParameter()` of the query builder | SQL text, table and column names, savepoint names, sort directions, and the second argument of `set()` and of the comparisons of `ExpressionBuilder` are SQL: written in code, or a placeholder, never taken from a request | `ServerTestCase::aValueIsDataWhateverItHolds`, `QueryBuilderTest::aValueIsDataWhateverItHolds`, `SchemaInspectorTest::injectionAttemptIsJustAnUnknownTable` |
| V1.3.2 no dynamic code | 1 | no `eval()`, no included file, no command | — | `ForbiddenConstructsTest::theSourceRunsNoCodeOrCommandAndPrintsNothing` |
| V1.3.3 safe characters | 2 | the charset is an allow-list of characters; a database name that would change on the way is refused, and so is a schema or a tenant that the server would take for another; the name of a tenant is quoted | — | `DialectAndTypeFixesTest::ACharsetThatCouldAlterTheDsnIsRejectedBeforeConnecting`, `DialectAndTypeFixesTest::ADatabaseNameTheDriverWouldChangeIsRefusedBeforeConnecting`, `PostgreSqlNameTest::aSchemaThatTheServerWouldReplaceGetsNoStatement`, `PostgreSqlNameTest::aDatabaseThatMySqlWouldReplaceGetsNoStatement`, `TenancyMiddlewareTest::aSessionOpensAtTheSchemaOfItsTenant` |
| V1.3.9 memcache injection | 2 | the default cache key is 64 hexadecimal digits | a `key` of its own holds only what PSR-16 allows | `ValuesAndDefaultsTest::theDefaultCacheKeyIsHexadecimalWhateverTheQueryHolds` |
| V1.3.10 format strings | 2 | every format is a constant | — | `ForbiddenConstructsTest::formatsAreConstants` |
| V1.4.2 integer overflow | 2 | an integer beyond the range of PHP is refused, not cut or wrapped, and so is the text of a number that a float cannot hold | the `bigint` type for unsigned 64-bit columns | `ScalarValueTest::rejectsWithoutEchoingTheValue`, `TypeConversionTest::aTextThatIsNoValueOfItsTypeIsRefused` |
| V1.5.2 deserialization | 2 | nothing is unserialized: a cached entry is plain rows, checked before use, and JSON becomes arrays | — | `ConnectionBehaviourTest::ATamperedCacheEntryCountsAsAMiss`, `ForbiddenConstructsTest::theSourceRunsNoCodeOrCommandAndPrintsNothing` |
| V2.1.1 validation rules documented | 1 | [What it accepts](#what-it-accepts) | the rules of its own data | this policy |
| V2.2.1 input validated | 1 | those rules hold before a connection or a statement; what does not fit is an exception, not a guess | the rules of its own data, the form of a `uuid` among them | `DsnParserTest::invalidDsns`, `DialectAndTypeFixesTest::anUnknownDriverIsAConfigurationError`, `TlsOptionsTest::ARequestTheDriverCannotApplyIsRefusedBeforeConnecting`, `TypeConversionTest::aTextThatIsNoValueOfItsTypeIsRefused` |
| V2.3.3 transactions | 2 | `transactional()` commits every write or none | put a business operation in one transaction, without DDL on MySQL and MariaDB, where the server commits before it | `ServerTestCase::aFailedWriteUndoesTheWholeTransaction`, `TransactionNestingTest::anExceptionUndoesTheWritesOfNestedTransactionsToo`, `MySqlServerTest::aDeadlockStoresNothingAndTheOperationCanBeRepeated`, `PostgreSqlServerTest::aRefusedCommitStoresNothingAndLeavesNoTransaction` |
| V2.3.4 locks | 2 | `advisoryLock()` and `tryAdvisoryLock()` hold a resource for one session | take the lock before the check, inside the transaction | `ServerTestCase::anAdvisoryLockExcludesOtherSessions`, `ServerTransactionTest::anAdvisoryLockThatTheServerRefusedIsAnException` |
| V8.4.1 tenants kept apart | 2 | `TenancyMiddleware` opens each session in its tenant's schema or database, and gives each tenant persistent sessions of its own; a tenant that is no string opens none, nor does one that the server would take for another; the key of a cached result holds the tenant; a condition of the query builder with an `OR` of its own does not widen the others | grants on the server; a connection for each tenant; no pooler that shares a session between them; the tenant's condition in each query of a table that tenants share | `PostgreSqlServerTest::tenancySetsTheSearchPathOnConnect`, `MySqlServerTest::tenancyRunsUseOnConnect`, `MySqlServerTest::aTenantWithoutADatabaseGetsNoConnection`, `TenancyMiddlewareTest::aTenantThatIsNoNameOpensNoSession`, `TenancyMiddlewareTest::aNameThatPostgreSqlWouldReplaceOpensNoSession`, `TenancyMiddlewareTest::aNameThatMySqlWouldReplaceOpensNoSession`, `PostgreSqlServerTest::aNameThatTheServerWouldReplaceLeavesEachSessionInItsSchema`, `MySqlServerTest::aNameThatTheServerWouldCutOpensNoSession`, `MySqlServerTest::aTenantBeyondTheLimitOfTheServerGetsNoConnection`, `TenancyMiddlewareTest::eachTenantHasAPoolOfItsOwn`, `ServerTestCase::persistentSessionsOfTwoTenantsStayApart`, `ServerTestCase::APersistentSessionThatWasMovedGoesBackToTheConfiguration`, `PostgreSqlServerTest::aCachedResultStaysWithItsTenant`, `ResultCacheScopeTest::aResultIsNotServedToAnotherConnection`, `QueryBuilderTest::aPredicateWithAnOrStaysInItsScope`, `ServerTestCase::aPredicateWithAnOrStaysInItsScope` |
| V11.2.1 validated implementations | 2 | `hash()` of PHP for cache keys, libpq and OpenSSL for TLS; no cryptography of its own | — | `ForbiddenConstructsTest::theOnlyHashIsSha256` |
| V11.2.3 128 bits of security | 2 | SHA-256 | the certificate and the cipher suites of the server | `ForbiddenConstructsTest::theOnlyHashIsSha256` |
| V11.4.1 approved hashes | 1 | SHA-256 only | — | `ForbiddenConstructsTest::theOnlyHashIsSha256` |
| V12.3.1 encrypted connections | 2 | with `tlsCaFile` the session runs over TLS or does not open; a TLS option is applied or refused, and nothing falls back to plain text | set `tlsCaFile` for every server that is not on the same machine: without it MySQL is in plain text; require TLS on the server too | `TlsServerTest::aServerThatTheAuthoritySignedIsReachedOverTls`, `TlsServerTest::theParametersOfLibpqAreApplied`, `ServerTestCase::anAuthorityLeavesNoFallbackToPlainText`, `ServerTestCase::anAuthorityTakesNoPersistentSessionInPlainText`, `TlsOptionsTest::ARequestTheDriverCannotApplyIsRefusedBeforeConnecting`, `TlsOptionsTest::aUnixSocketOfPostgreSqlTakesNoRequest`, `DsnParserTest::invalidDsns` |
| V12.3.2 certificates verified | 2 | the authority and the host name are verified before the credentials are sent; no weaker option replaces that | — | `TlsServerTest::aServerThatAnotherAuthoritySignedIsRefused`, `TlsServerTest::aServerWhoseCertificateNamesAnotherHostIsRefused`, `TlsServerTest::aPersistentSessionThatNobodyVerifiedIsNotHandedOver`, `TlsServerTest::aWeakerSslmodeDoesNotReplaceTheAuthority`, `TlsServerTest::weakerAttributesDoNotReplaceTheAuthority` |
| V12.3.4 internal authority | 2 | only the authority in `tlsCaFile` is trusted, not those of the system or of php.ini | one authority for its databases | `TlsServerTest::aServerThatAnotherAuthoritySignedIsRefused`, `TlsServerTest::theAuthoritiesOfPhpIniAreNotTrusted`, `TlsOptionsTest::anAuthorityVerifiesAMySqlServerWhateverTheAttributesSay` |
| V13.1.1 connections documented | 2 | [What it connects to](#what-it-connects-to) | the list of its own services | this policy |
| V13.2.3 no default credentials | 2 | no user name or password by default | — | `ValuesAndDefaultsTest::theParametersNameNoDefaultAccount` |
| V13.3.1 secrets | 2 | `var_dump()` and `print_r()` mask the password, and it stays out of traces, messages and logs; `sslpassword`, which a trace would show, is refused; no secret is in the source | keep it in a secret manager, and rotate it; do not serialize or encode `ConnectionParams`, which gives it to the driver | `CredentialExposureTest::ADumpOfTheParametersMasksThePassword`, `CredentialExposureTest::ADumpOfTheRegistryNamesTheConnectionsOnly`, `CredentialExposureTest::ARejectedDsnStaysOutOfTheStackTrace`, `CredentialExposureTest::thePassphraseOfAClientKeyIsRefusedInsteadOfShown`, `FailureHandlingTest::passwordParameterIsSensitive`, `kcode secret:scan` |
| V14.2.2 sensitive data in caches | 2 | only `executeCacheQuery()` writes to a cache, for the `ttl` of its `CacheProfile`, and no row of an open transaction | keep sensitive rows out of it; a `ttl` of 0 leaves the expiry to the store | `ConnectionBehaviourTest::onlyACachedQueryReachesTheStore`, `ServerTestCase::rowsReadInATransactionStayOutOfTheStore`, `ResultCacheScopeTest::rowsReadInATransactionStayOutOfTheStore`, `ConnectionBehaviourTest::ATtlOfZeroCachesWithoutExpiry` |
| V15.1.1 remediation times | 1 | [Dependency remediation](#dependency-remediation) | the times of its own dependencies | this policy |
| V15.1.2 inventory of components | 2 | `composer.lock` and `devkit.lock`, from Packagist and GitHub, and a CycloneDX SBOM in each CI run | its own inventory | `composer sbom`, `DevKitProvenanceTest::verifiedToolchainPrecedesAllGatesAndSpecificationFailureRemainsMandatory` |
| V15.1.3 costly operations documented | 2 | [What costs time or memory](#what-costs-time-or-memory) | the limits of its own operations | this policy |
| V15.2.1 components up to date | 1 | both locks are audited in each CI run, and an advisory fails it | its own audits | `composer security` |
| V15.2.2 availability | 2 | the attempts and waits of a retry are bounded; a bulk insert is split; a lock can be tried without waiting | the limits in the table above | `FailureHandlingTest::retryGivesUpAfterMaxAttempts`, `FailureHandlingTest::fullJitterStaysUnderTheCeiling`, `QueryBuilderSqlTest::bulkInsertSplitsByThePlaceholderLimit`, `ServerTestCase::anAdvisoryLockExcludesOtherSessions` |
| V15.2.3 no extra functionality | 2 | an installation holds `src/` and the documents: no test, tool or lock | leave `ProfilingMiddleware` out of production | `ProjectStructureTest::anInstallationHoldsTheSourceAndItsDocuments` |
| V15.3.5 types and strict comparison | 2 | strict types in every file and strict comparisons only | — | `ArfaConformanceTest::everyFileDeclaresStrictTypes`, `ForbiddenConstructsTest::comparisonsAreStrict` |
| V16.1.1 inventory of logs | 2 | [What it logs](#what-it-logs) | where its logs go, who reads them and for how long | this policy |
| V16.2.5 sensitive data in logs | 2 | a log record holds no bound value and no password | bind values instead of writing them into the SQL; protect the listeners of the events, which carry the values | `PsrPortsTest::loggingMiddlewareNeverLogsParameterValues`, `ConnectionBehaviourTest::theLoggerSeesConnectionDetailsButNotValues` |
| V16.3.4 failures of security controls | 2 | `LoggingMiddleware` logs a failed connect as an error, a refused certificate among them | add it as the outermost middleware; log the exceptions of statements | `ConnectionBehaviourTest::theLoggerSeesARefusedConnectionButNotThePassword`, `TlsServerTest::ARefusedCertificateIsReported` |
| V16.4.1 log injection | 2 | the message of a record is fixed and data stays in the context; the message of an exception holds no data | a formatter that encodes the context | `ConnectionBehaviourTest::theMessageOfARecordHoldsNoData`, `ExceptionConformanceTest::messagesInterpolateOnlyPackageIdentifiers` |
| V16.5.1 generic errors | 2 | a message has a code and no SQL, value, DSN or text of the driver | a text of its own for its clients; `getPrevious()` keeps the driver's | `FailureHandlingTest::dsnErrorsNeverEchoTheDsn`, `FailureHandlingTest::mySqlDuplicateIsUniqueViolationWithoutTheValue`, `FailureHandlingTest::mySqlUnknownDatabaseIsConfigurationWithoutSql`, `FailureDataTest::aFailedConversionNamesBothTypesAndNeverTheValue`, `TypeConversionTest::aTextThatIsNoValueOfItsTypeIsRefused` |
| V16.5.2 a failed service | 2 | a server that is down or refused is an exception, never a weaker connection; only the connect is retried | a circuit breaker, and what to show meanwhile | `ConnectionBehaviourTest::AMySqlServerThatRefusesTheConnectionIsAConnectionFailure`, `FailureHandlingTest::retryNeverRepeatsConfigurationErrors`, `ServerTestCase::anAuthorityLeavesNoFallbackToPlainText` |
| V16.5.3 no fail-open | 2 | a failed begin, savepoint, commit, tenant switch or statement stops the operation, and the package knows the state of the transaction afterwards: when the server has ended it, nothing runs outside it by mistake | do not repeat a write whose commit failed without checking it; read each result to its end where PDO does not buffer it, and let a procedure return its rows last | `TransactionBeginFailureTest::failedDriverBeginDoesNotInventAnOpenTransaction`, `TransactionEventFailureTest::failedNestedCommitNotificationDoesNotRollBackCallerTransaction`, `ServerTestCase::aRejectedBeginNotificationClosesTheServerTransaction`, `EndedTransactionTest::aCallbackThatHidesTheFailureStoresNothing`, `ServerTransactionTest::aRefusedReleaseOfASavepointReachesTheCaller`, `ServerTestCase::ASessionThatTheServerClosedStoresNothing`, `ServerTestCase::aSessionThatIsLostBeforeTheCommitCommitsNothing`, `MySqlServerTest::aCallbackThatHidesADeadlockStoresNothing`, `MySqlServerTest::nothingFollowsADeadlockThatNobodyRead`, `MySqlServerTest::nothingRunsAfterADefinitionThatCommitted`, `PostgreSqlServerTest::aCallbackThatHidesAnErrorIsNotReportedAsCommitted`, `PostgreSqlServerTest::anErrorAmongTheRowsIsNotReportedAsCommitted`, `TenancyMiddlewareTest::ASwitchThatFailsGivesNoSession`, `ErrorConversionTest::pdoErrorModeSilentStillFails`, `ServerTestCase::aFailedWriteUndoesTheWholeTransactionWhenPdoIsSilent`, `PostgreSqlServerTest::aRefusedCommitIsAnExceptionWhenPdoIsSilent` |

### Left to the application

| Level 1 | Level 2 | Subject | Why, and what the package offers |
|---|---|---|---|
| V5.3.2 | V1.3.6 | file paths and request forgery | `host`, `port`, the SQLite path and `tlsCaFile` are configuration; a DSN names one of the known schemes, and a database name cannot choose the server |
| V2.2.2, V2.3.1 | V2.1.2, V2.1.3, V2.2.3, V2.3.2, V2.4.1 | business rules, their order and limits, automation | the package sees statements and values, not the operation behind them |
| V8.1.1, V8.2.1, V8.2.2, V8.3.1 | V8.1.2, V8.2.3 | authorization | the package runs what it is asked; grants on the server back the application's rules |
| — | V11.1.1, V11.1.2 | keys and cryptographic inventory | the package holds no key: it uses SHA-256 for cache keys, and the TLS of libpq and OpenSSL |
| — | V13.4.2 | debug modes | `ProfilingMiddleware` keeps the SQL of every statement in memory: leave it out of production |
| — | V14.1.1, V14.1.2, V14.2.3, V14.2.4 | classes of data and their protection | the package does not know what a column holds; it sends data to the configured server only |
| V15.3.1 | V15.3.3 | fields returned and written | a query returns the columns that it names; `insert()` and `update()` write each key that they get, so build that array from a list of allowed fields |
| — | V16.2.1, V16.2.3, V16.2.4 | metadata, destinations and format of logs | the logger adds the time and the request to the records of `LoggingMiddleware` |
| — | V16.3.1, V16.3.2, V16.3.3 | authentication, authorization and bypass attempts in logs | the package authenticates no user; a refused database account is logged as a failed connect |

### Left to the deployment

| Level 1 | Level 2 | Subject | Why, and what the package offers |
|---|---|---|---|
| — | V11.2.2 | replaceable algorithms | libpq, OpenSSL and the server choose them; the password and the authority come with the parameters of each connection |
| V12.1.1 | V12.1.2 | TLS versions and suites | set them on the server. libpq asks for TLS 1.2 or later and takes `ssl_min_protocol_version` in the DSN; pdo_mysql follows the configuration of OpenSSL |
| — | V12.1.3 | client certificates | the server verifies them; the package sends the one in `sslcert` and `sslkey` of a PostgreSQL DSN, with a key that has no passphrase, or in `ATTR_SSL_CERT` and `ATTR_SSL_KEY` of `driverOptions` on MySQL |
| — | V13.2.1, V13.2.2 | accounts of services and their rights | an account for each application, with the grants that it needs and no more |
| — | V13.2.4, V13.2.5 | allowed destinations | the network allows the database servers and nothing else |
| — | V13.3.2 | access to secrets | the secret manager |
| V13.4.1 | — | source control metadata | Composer installs the archive of a release, which has none (`--prefer-dist`) |
| — | V16.2.2, V16.4.2, V16.4.3 | clocks, protection and transport of logs | the log system |

### Not applicable

| Requirement | Why |
|---|---|
| V1.2.1–V1.2.3, V1.2.5–V1.2.9 | no HTML, URL, JavaScript, command, LDAP, XPath or LaTeX is written, and every regular expression is a constant |
| V1.3.1, V1.3.4, V1.3.5, V1.3.7, V1.3.8, V1.3.11 | no HTML, SVG, markup, template, JNDI or mail |
| V1.4.1, V1.4.3 | PHP manages the memory |
| V1.5.1 | no XML |
| V3, V4, V17 | no browser, HTTP service, GraphQL, WebSocket or WebRTC |
| V5, other than V5.3.2 | no upload or download |
| V6, V7, V9, V10 | no user, session, token or OAuth: the database server authenticates its own accounts |
| V11.3, V11.4.2–V11.4.4, V11.5.1, V11.6.1 | no encryption, stored password, signature, key or secret of its own; random numbers only spread retries and reads and tell databases in memory apart |
| V12.2, V12.3.3 | no HTTP service |
| V13.4.3–V13.4.5 | no web server |
| V14.2.1, V14.3 | no URL and no browser |
| V15.3.2, V15.3.4, V15.3.6, V15.3.7 | no HTTP client, proxy, JavaScript or request parameter |

## Hardening checklist

- Set `tlsCaFile` for every server that is not on the same machine, and require
  TLS on the server.
- Give each application, and each tenant where you can, a database account of
  its own with only the grants that it needs.
- Keep the password in a secret manager, and never in a DSN in the code.
- Bind every value; choose table names, column names and sort directions from a
  list in the code.
- Open a connection for each tenant, and keep poolers in session mode.
- Set `PDO::ATTR_TIMEOUT` and a limit for the time of a statement.
- Give a `ttl` to each `CacheProfile`, and leave sensitive rows out of the cache.
- Add `LoggingMiddleware` as the outermost middleware, with a formatter that
  encodes the context, and leave `ProfilingMiddleware` out of production.

## Verification

- `kcode test --group=fail-closed` runs the cases that must be refused.
- The server cases need `KARIRICODE_DATABASE_PGSQL_URL` and
  `KARIRICODE_DATABASE_MYSQL_URL`. A skipped case verifies nothing.
- `TlsServerTest`, the evidence for TLS against real servers, runs only where
  servers with a certificate are started, and is skipped elsewhere, in CI too.
  `eval "$(tools/ci/tls-servers.sh start)"` starts them in Docker and sets the
  variables of the test; `tools/ci/tls-servers.sh stop` removes them.
- `composer security` validates the manifest, audits both locks, scans the
  repository for secrets and runs the cases that must be refused.

## Supply chain

The runtime needs PDO, with the driver of the database that the deployment
installs, and four packages of interfaces: `kariricode/contract` for the
exception families and the retry policy of the ecosystem, and
`psr/event-dispatcher`, `psr/log` and `psr/simple-cache` for the ports of events,
logging and cache.

- `composer.lock` and `devkit.lock` are committed, with the commit of each
  package. `composer security` audits both, in each CI run too.
- CI actions are pinned by full commit SHA. The installation of the DevKit
  verifies its digest, its signed tag and the provenance of its build.
- `composer sbom` writes a CycloneDX 1.5 SBOM from the locks.
- A release is a signed tag of a commit that passed CI (KaririCode Specification
  §32.2).
