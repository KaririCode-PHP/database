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

The tools come from [KaririCode Devkit](https://github.com/KaririCode-PHP/devkit)
(`kcode`): install once the release that [ci.yml](.github/workflows/ci.yml) pins
by version and SHA-256. CI installs it with
`tools/ci/install-admitted-devkit.sh`, which also verifies its signed tag and the
provenance of its build; `tools/ci/test-install-admitted-devkit.sh` tests, offline,
that a forged or failed download is refused.

## Gates (KaririCode Specification 4.11.0 §29.1)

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
- Exceptions: one final class for each failure, with one code in 6000–6199 and one contract family, that of who can fix it; a private constructor, and a named one for each rule that the failure breaks; an interface of the group, such as `QueryException`; messages with a `[DB_nnnn]` prefix that never echo SQL, driver text, DSNs or values (E-047).
- Section markers are exactly 72 characters measured from `//`.

## Adding an error code

Pick the family first (it decides the HTTP mapping), take the next free number in the class block, add a named factory whose message is a literal, then regenerate SPEC §12. `ExceptionConformanceTest` checks range, uniqueness and prefix.

## Decisions

Architectural changes need an ADR in `docs/adr/` (Context, Decision, Alternatives Considered, Consequences, References). Every bug fix ships with a test that fails without it.
