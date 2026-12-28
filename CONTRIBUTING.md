# Contributing

## Setup

PHP 8.4 or 8.5 with `pdo_sqlite`; PCOV or Xdebug for the mutation gate.
Validate both PHP versions and run the native PostgreSQL and MariaDB suites
when the corresponding services are available.

```bash
composer install
kcode init        # the toolchain pinned in devkit.php (KaririCode Devkit, ADR-016)
composer check
```

Use [DevKit 1.14.0](https://github.com/KaririCode-PHP/devkit/releases/tag/v1.14.0).
Verify its signed tag, PHAR and attestation bundle SHA-256, and exact source
provenance before installation, following the [official consumer verification
procedure](https://github.com/KaririCode-PHP/devkit/blob/bc3bd674e5ec4aa685ead489cbe4174bf8d12015/docs/RELEASES.md).
The hosted CI uses `tools/ci/install-admitted-devkit.sh` with reviewed pins.
Only the tag metadata requests use the existing stage-local read-only GitHub
token, without redirects or unauthenticated fallback; artifact downloads and
attestation verification do not receive it. The offline fixture
`tools/ci/test-install-admitted-devkit.sh` checks confinement and fail-closed
behavior; it does not certify a live release.

## Gates (KaririCode Specification 4.10.1 §29.1)

| Script | Passes when |
|---|---|
| `composer phpstan` | level max on `src` and `tests`, 0 errors |
| `composer psalm` | errorLevel 1, 0 errors |
| `composer cs-check` | no file to fix (`@PER-CS3.0`) |
| `composer complexity` | cyclomatic ≤ 10, cognitive ≤ 15, nesting ≤ 3, parameters ≤ 4, named arguments at 3+ arguments; exceptions only with a written reason in `tools/complexity-baseline.json` |
| `composer test` / `composer test-conformance` | green; risky tests, warnings, notices and deprecations fail |
| `composer infection` | MSI and covered MSI ≥ 80, as committed in `infection.json5` |
| `composer security` | valid manifest, no advisories in the runtime or the toolchain, no secrets, and the cases that must be refused are (`kcode test --group=fail-closed`) |
| `kcode --no-docker spec:check` | Specification declarations and root configurations conform; Database requires ASVS level 2 under §22 |
| `composer perf-cachegrind` | reviewed instruction lanes stay within the committed tolerance when the recorded toolchain and PHP build match |

Keep earlier quality records as they are, and record new results against the
exact commit they were measured on.

## Rules

- `declare(strict_types=1)`; one type per file; concrete classes `final`; value objects `final readonly`.
- No `*Manager`, `*Helper`, `*Util` or `*Interface` names; no zero-argument `getX()`/`setX()`; no static properties; no `method_exists()` duck typing: type against `kariricode/contract` or a PSR interface.
- Exceptions: named factories only (private constructors), one contract family per class, a code in 6000–6199 with a `[DB_nnnn]` prefix, and messages that never echo SQL, driver text, DSNs or values (E-047).
- Section markers are exactly 72 characters measured from `//`.

## Adding an error code

Pick the family first (it decides the HTTP mapping), take the next free number in the class block, add a named factory whose message is a literal, then regenerate SPEC §12. `ExceptionConformanceTest` checks range, uniqueness and prefix.

## Decisions

Architectural changes need an ADR in `docs/adr/` (Context, Decision, Alternatives Considered, Consequences, References). Every bug fix ships with a test that fails without it.
