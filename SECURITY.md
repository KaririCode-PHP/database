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

Report vulnerabilities privately to [security@kariricode.org](mailto:security@kariricode.org), not in a public issue. Supported line: 5.x.

## Properties this package guarantees

- Values are always bound as parameters. Identifiers taken from configuration (schema names) are escaped; the PostgreSQL charset is validated before use.
- Exception messages never contain SQL, driver text, DSNs or values (Spec V4.3.3 E-047); `ConnectionParams` redacts the password in `__debugInfo()` and marks it `#[\SensitiveParameter]`.
- `LoggingMiddleware` logs the SQL template and the parameter count, never parameter values.
- An advisory lock that is not acquired throws; the caller never proceeds without it.
- Retries cover connection establishment only, so a transaction is never replayed.

## ASVS 5.0 requirement map

The target is level 1 (`extra.kariricode.asvs`); level 2 rows are listed where the package already helps. ASVS verifies applications, so each row names what the package does and what stays with the application. Requirement texts: [OWASP ASVS 5.0.0](https://github.com/OWASP/ASVS/tree/v5.0.0).

| Requirement | Level | What the package does | Left to the application | Evidence |
|---|---|---|---|---|
| V1.2.4 parameterized queries | 1 | values are always bound as parameters, with their declared types; identifiers the package writes are quoted with their quotes doubled; a charset that could alter the DSN is refused before connecting | never concatenate request data into the SQL template | `testNamedParameter`, `testPositionalParameters`, `testDeclaredParameterTypesReachTheDriver`, `testIdentifiersDoubleTheirQuotes`, `testACharsetThatCouldAlterTheDsnIsRejectedBeforeConnecting` |
| V8.4.1 cross-tenant controls | 2 | `TenancyMiddleware` points every new session, retries included, at the tenant's schema (`SET search_path`, `USE`), with the name quoted | resolve the tenant from trusted data | `testTenancySetsTheSearchPathOnConnect`, `testTenancyRunsUseOnConnect` |
| V13.3.1 secrets management | 2 | the password is `#[\SensitiveParameter]` and `ConnectionParams::__debugInfo()` redacts it | read it from a secret store | `testPasswordParameterIsSensitive` |
| V15.1.2 SBOM | 2 | `composer.lock` committed; `composer sbom` writes CycloneDX 1.5; `composer audit` in `composer security` | keep the application's own inventory | `composer sbom` |
| V16.2.5 sensitive data in logs | 2 | `LoggingMiddleware` logs the SQL template and the parameter count, never parameter values | — | `testLoggingMiddlewareNeverLogsParameterValues`, `testTheLoggerSeesConnectionDetailsButNotValues` |
| V16.5.1 generic error messages | 2 | messages never contain SQL, driver text, DSNs or values (E-047); they interpolate only the package's own identifiers | answer clients without exception messages | `testDsnErrorsNeverEchoTheDsn`, `testMySqlDuplicateIsUniqueViolationWithoutTheValue`, `testMySqlUnknownDatabaseIsConfigurationWithoutSql`, `testMessagesInterpolateOnlyPackageIdentifiers` |
| V16.5.3 fail securely | 2 | an advisory lock that is not acquired throws, so the caller never proceeds without it; `RetryMiddleware` retries the connect only, never a statement, and never a configuration error | — | `testAnAdvisoryLockExcludesOtherSessions`, `testRetryNeverRepeatsConfigurationErrors`, `RetryMiddleware` |

## Supply chain (Spec V4.3.3 §32)

- CI actions are pinned by full commit SHA, not by tag (tags are mutable: CVE-2025-30066).
- `composer security` runs `composer validate --strict`, `composer audit` and `kcode secret:scan`.
- `composer sbom` writes a CycloneDX 1.5 SBOM.
- `composer.lock` is committed.
