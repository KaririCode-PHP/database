# QD-V480-COMPLIANCE: kariricode/database

Quality record against KaririCode Specification 4.8.1 (§29.4), written from
measured runs: the CI run of `main` at `b4f4b112bb8c968ab0fcd38e0af334fba77c6957`
(2026-12-17), [run 50133339206](https://github.com/KaririCode-PHP/database/actions/runs/50133339206), on PHP 8.4.29 with
KaririCode Devkit 1.9.0 (`kcode.phar`, SHA-256
`a60e91f4e53086d371afae19967cfca9de83092665de304c2cfe7f8d24176d4b`) and the
tools locked in `devkit.lock`. The component version is 5.1.0, released from this revision.

**Status: PASS** — every §29.1 check that applies ran and passed.

**Standards:** Specification 4.8.1; ARFA 1.3 level 1; ASVS 5.0 level 1 (`composer.json`, `extra.kariricode`).

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Code style | `composer cs-check` | 0 files to fix, @PER-CS3x0 | Found 0 of 131 files to fix | pass |
| Static analysis | `composer phpstan` | level max, 0 errors, no baseline | no errors | pass |
| Type coverage | `composer psalm` | error level 1, 0 errors, no baseline | no errors | pass |
| Complexity | `composer complexity` | §13 budgets | 602 methods within the §13 budgets of the Specification 4.8.0; 0 accepted breaches | pass |
| Algorithmic cost | `kcode perf:audit` | 0 findings outside the baseline | 92 file(s) in 126 ms, 0 finding(s), 0 accepted by the baseline | pass |
| Instruction counts | `composer perf-cachegrind` | every lane within 1% of the baseline (§13.4, E-078) | database-query 8,465,010 (opcache) and 7,730,766 (jit), database-builder 12,513,592 (opcache) and 9,850,907 (jit) instructions per steady pass, PHP 8.4.28, +0.00% of the baseline (local run; ADR-017) | pass |
| Unit tests | `composer test` | every suite passes; failOn* set | 346 tests, 2583 assertions | pass |
| Mutation | `composer infection` | MSI and covered MSI ≥ 80% | covered-code MSI 94%, mutation code coverage 100%, 72 escaped | pass |
| Security | `composer security` | no advisory; secret scan clean | no advisory, secret-scan: 0 finding(s) | pass |
| Specification | `kcode spec:check` | 0 failed | passed (6 passed, 2 warning(s), 0 failed, 0 incomplete) | pass |
| Examples (§17.3) | `kcode docs:examples:run` | 0 failed | 16 examples: 1 passed, 0 failed, 15 illustrative not run. | pass |

PHPStan and Psalm run without a baseline, and the `perf:audit` baseline is empty.

The warnings of `kcode spec:check` say that kcode 1.9.0 checks against the
4.8.0 manifest it bundles while the component declares 4.8.1, a patch that
changes no rule (E-093), and that `.php-cs-fixer.dist.php` enables
`@PER-CS3.0`, which the specification accepts in place of `@PER-CS3x0`.
One inline `@psalm-suppress DeprecatedMethod` stays in
`DefaultConnection::setTransactionIsolation()`: the contract gets the
replacement of the deprecated method in 6.0.0 (ADR-017).

## Reproduction

CI repeats every row above but the instruction counts on each push to
`main` ([run 50133339206](https://github.com/KaririCode-PHP/database/actions/runs/50133339206)), with MySQL and PostgreSQL. CI does not install
Valgrind: `composer perf-cachegrind` runs where it is installed, against the
baseline in `tools/quality/devkit-instructions.json` (PHP 8.4.28, OPcache
with and without the JIT; ADR-017).

## Not automated

Open, not scored (E-006):

- G2: the content criteria C1–C5 of the documentation, beyond the examples
  that run.
- G3: a manual review for P0 issues.
- The coverage floors of §19.5: CI does not publish a coverage report.

## Open items

| Item | Owner |
|---|---|
| Signed tag for the release (§32.2) | author |
| Dependency review in CI needs the repository's dependency graph | author |
| A class per code, with the family of who can fix each failure (§8.4): listed in `tests/Conformance/ExceptionShapeTest.php` | 6.0.0 (ADR-017) |
| Rename `setTransactionIsolationSql()`; remove `isNull()` and `isNotNull()` and the `NotFound` family of `SchemaException` | 6.0.0 (ADR-017) |
