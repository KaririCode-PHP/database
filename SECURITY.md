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

Report vulnerabilities privately to [security@kariricode.org](mailto:security@kariricode.org),
not in a public issue. Supported line: 5.x. Include the affected version,
impact and a minimal synthetic reproduction in private reports. Follow
KaririCode Specification §24.6 for triage, private remediation, validation and
coordinated disclosure.

## Threat model and component boundaries

The assets are query parameters, application data, connection credentials,
transaction state, tenant context and result caches. The actors are application
code, database clients, the database server, middleware and optional cache or
logging services. Trust boundaries occur when application-provided connection
configuration and SQL reach the drivers, when a transaction crosses the driver
or listener boundary, and when results or diagnostics cross a cache or logging
port. The following threats are hypotheses for the DBAL boundary, not findings
or claims about downstream deployments.

| Threat (STRIDE-informed) | Component control | Residual responsibility | ASVS 5.0 |
|---|---|---|---|
| Tampering with parameter data or identifiers | Typed bound parameters, quoted generated identifiers and validated charset | Use parameterized queries, allow only intended query operations and provide trusted SQL templates | V1.2.4 |
| Unauthorized access to tenant data | Tenant session routing through the middleware | Authenticate and authorize tenant operations, configure database permissions and establish isolation across all data paths | V8.4.1 |
| Disclosure of backend secrets or data | Sensitive password parameter and masked debug representation; generic public exception messages | Obtain credentials from a secret manager, manage rotation and protect diagnostic sinks | V13.3.1, V16.5.1 |
| Disclosure during network communication | PDO integration uses application-provided deployment configuration | Establish and verify encrypted authenticated external connections and trust configuration; local SQLite does not have a server transport | V12.3.1, V12.3.2, V12.3.4 |
| Information disclosure through telemetry | Bound parameter values are not logged by the logging middleware | Keep SQL templates and connection metadata appropriate to their data protection level and enforce logging policy and sink access | V16.2.5 |
| Tampering with cached results | Invalid result shapes are treated as misses | Use appropriately controlled storage and scope it to authorized data; validate integrity, isolation and lifecycle for the deployment | V8.4.1 |
| Invalid transaction continuation after failures | Reject failed begin/savepoint operations, preserve transaction ownership and do not retry statements | Handle errors without assuming that an external effect was undone; synchronize operations through the application's authorized transaction boundary | V16.5.3 |
| Supply-chain tampering | Locked dependencies, verified DevKit installation and CycloneDX SBOM | Maintain dependency inventory, track advisories and approve remediation policy | V15.1.1, V15.1.2 |

## ASVS 5.0 requirement map and admission status

KaririCode Specification 4.10.3 §22 requires Database components to reach L2.
The current manifest still declares L1 and the L2 target is not yet admitted.
ASVS verifies applications; the following rows distinguish tested component
contributions from responsibilities that must be established at the application
or deployment boundary. A test name identifies a concrete contribution, not
an application-level certification. An unverified control is not claimed.
Requirement texts: [OWASP ASVS 5.0.0](https://github.com/OWASP/ASVS/tree/v5.0.0).

| Requirement | Level | Component evidence and scope | Additional evidence or application responsibility |
|---|---|---|---|
| V1.2.4 parameterized queries | 1 | `QueryBuilderTest::namedParameter`, `QueryBuilderTest::positionalParameters`, `ConnectionBehaviourTest::declaredParameterTypesReachTheDriver`, `PlatformAndSchemaTest::identifiersDoubleTheirQuotes`, `DialectAndTypeFixesTest::ACharsetThatCouldAlterTheDsnIsRejectedBeforeConnecting` | Use trusted SQL templates and bound request data. |
| V8.4.1 cross-tenant controls | 2 | `PostgreSqlServerTest::tenancySetsTheSearchPathOnConnect` and `MySqlServerTest::tenancyRunsUseOnConnect` verify routing; `ConnectionBehaviourTest::ATamperedCacheEntryCountsAsAMiss` verifies shape rejection. These are not proofs of complete cross-tenant authorization. | Establish and verify authorized isolation for the actual tenant deployment. |
| V12.3.1, V12.3.2, V12.3.4 network transport | 2 | Network transport controls are not yet claimed in this component-level record. SQLite is an in-process database. | Verify encrypted authenticated deployment connections, server identity and trust policy. |
| V13.3.1 secrets management | 2 | `FailureHandlingTest::passwordParameterIsSensitive` verifies the sensitivity attribute. `ConnectionParams::__debugInfo()` masks the password. | Secret creation, storage, access, rotation and destruction belong to the application secret-management boundary; the component is not itself a vault. |
| V15.1.1 remediation policy | 1 | The risk-based remediation policy must be approved and bound to the release evidence. | Maintain dependency monitoring and remediation obligations throughout deployment. |
| V15.1.2 SBOM | 2 | `composer sbom`, locked dependencies and `DevKitProvenanceTest::verifiedToolchainPrecedesAllGatesAndSpecificationFailureRemainsMandatory`. | Maintain the deployment inventory and trusted sources. |
| V16.2.5 sensitive-data logging | 2 | `PsrPortsTest::loggingMiddlewareNeverLogsParameterValues`, `ConnectionBehaviourTest::theLoggerSeesConnectionDetailsButNotValues` verify bound-value omission. | The complete data classification, allowed SQL templates, connection metadata, logger configuration, sinks and retention remain application concerns. |
| V16.5.1 generic error messages | 2 | `FailureHandlingTest::dsnErrorsNeverEchoTheDsn`, `FailureHandlingTest::mySqlDuplicateIsUniqueViolationWithoutTheValue`, `FailureHandlingTest::mySqlUnknownDatabaseIsConfigurationWithoutSql` and `ExceptionConformanceTest::messagesInterpolateOnlyPackageIdentifiers` verify public exception-message boundaries. | Return generic consumer-facing errors and protect diagnostic channels. |
| V16.5.3 fail securely | 2 | `TransactionBeginFailureTest`, `TransactionEventFailureTest`, `ServerTestCase` transaction lifecycle rejection tests, `ServerTestCase::anAdvisoryLockExcludesOtherSessions`, `FailureHandlingTest::retryNeverRepeatsConfigurationErrors`, `FailureHandlingTest::retryGivesUpAfterMaxAttempts`, `ErrorConversionTest::pdoErrorModeSilentStillFails`. | Preserve transaction ownership and reconcile uncertain external outcomes without blind retries. |

All applicable L2 requirements and their remaining responsibilities need review
against the exact release candidate; the component does not claim end-to-end
application compliance. Specification §24.1 and §29.3 require successful
independent security admission, not just an ordinary CI or dependency audit.

## Verification

- `kcode test --group=fail-closed` runs the explicitly marked rejection cases.
  The native PostgreSQL and MySQL/MariaDB services must be available for the
  server cases. Skipped server cases are not full verification.
- `composer security` validates Composer, audits both locked dependency sets
  and runs the DevKit secret scan and self-test.
- The release gate separately requires completion of all applicable security
  checks and the approved policy; incomplete evidence never passes.

## Supply chain (Specification §32)

The runtime uses PHP/PDO and `kariricode/contract` for the ecosystem's contracts;
`psr/event-dispatcher`, `psr/log` and `psr/simple-cache` provide interoperable
ports for events, logging and result caching respectively. Driver extensions
are installed by the deployment for the database it uses.

- CI actions are pinned by full commit SHA. DevKit installation verifies
  the pinned digest, signed tag and build provenance before use.
- `composer.lock` and `devkit.lock` are committed and audited as applicable.
- `composer sbom` writes a CycloneDX 1.5 SBOM from the locks.
- Published releases require a verified signed tag of the admitted revision
  and the corresponding release evidence.
