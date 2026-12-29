# QD-V4110-COMPLIANCE: kariricode/database

Quality record of version 5.2.0 against KaririCode Specification 4.11.0 (§29.4).
The gates ran on 2026-12-29 on revision [`d8b4d49e8`](https://github.com/KaririCode-PHP/database/commit/d8b4d49e8cc9de42d865fc9a11700880e40cbdb0),
with PHP 8.4.29, the official KaririCode DevKit 1.15.0 (`kcode.phar`, SHA-256
`27d68088e0d467b7c1f2a3349dab10608198415d88ef086192c7b56169a1bc9a`) and the tools locked in `devkit.lock`.
The commits after it add these results, the day of the release and corrections of documents, and change nothing else.

- **Status: PASS** (G1, G4 and G5)

**Standards:** Specification 4.11.0; ARFA 1.3 level 1; ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`).

G6, the security gate of §24, runs on the exact commit of the release, so its result cannot be
in this file: the GitHub release carries its evidence.

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Static analysis | `composer phpstan` | level max, no error, no baseline | no error | pass |
| Code style | `composer cs-check` | no file to fix (`@PER-CS3x0`) | 0 of 167 files | pass |
| Complexity | `composer complexity` | budgets of §13, cognitive complexity included | 714 methods within the budgets, 0 accepted | pass |
| Algorithmic cost | `composer perf-audit` | no finding outside the baseline (§13.3) | 100 files, 0 findings, 0 accepted | pass |
| Instruction counts | `composer perf-cachegrind` | each lane within 1% of its baseline (§13.4) | database-query: 8,489,031 opcache (+0.28%), 7,619,681 jit (-1.44%); database-builder: 12,586,585 opcache (+0.58%), 9,653,899 jit (-2.00%) instructions per steady pass | pass |
| Unit tests | `composer test` | every suite passes; no failure, warning, deprecation or risky test | 1,550 tests, 7,201 assertions | pass |
| Coverage | `kcode test --coverage` | §19.5: 90% of the domain, 80% overall | lines: 99.59% (1,927 of 1,935), domain 99.56% (1,806 of 1,814); branches: 98.95% (1,796 of 1,815), domain 99.00% (1,683 of 1,700); counted on a copy of `src/` in which the 122 unqualified calls of functions such as `substr()` have a leading backslash, because PHP 8.4 compiles each of them to two paths and the second one, a function of that name in the namespace, does not exist | pass |
| Mutation | `composer infection` | MSI and covered-code MSI at least 80% (§19.4) | covered-code MSI 96%, 2,564 mutants, 93 not detected | pass |
| Conformance | `composer test-conformance` | the rules of §29.2 pass | 70 tests, 3,219 assertions, part of the suite above | pass |
| Type coverage | `composer psalm` | error level 1, no error, no baseline | no error | pass |
| Security | `composer security` | no advisory, no secret, the fail-closed suite passes (§24) | no advisory in the project and toolchain locks, 0 secrets, 584 fail-closed tests | pass |
| Specification | `kcode spec:check` | nothing failed | 7 checks passed, 1 warning | pass |
| Examples (§17.3) | `kcode docs:examples:run` | every example that is not illustrative runs | 72 run, 21 illustrative | pass |

## Reproduction

[CI run 52510910174](https://github.com/KaririCode-PHP/database/actions/runs/52510910174) ran every check above except coverage and the instruction counts,
which CI does not repeat. Coverage ran on the same revision in a container without network, with PCOV for lines and Xdebug for branches, PHP 8.4.27: `kcode test --coverage`, and PHPUnit with `--path-coverage`. Xdebug 3.4.5 had one correction there, a bounds check that it lacks when a generator resumes and without which it can end the process.
The instruction counts ran in a container without network, with Valgrind 3.24.0 and PHP 8.4.28, the build of the baseline.

## Not automated

An independent reviewer decided these gates on 2026-12-29, on revision
`d8b4d49e8cc9de42d865fc9a11700880e40cbdb0`. The reviewer is an AI agent (Claude) that wrote
the first version of four corrections of the code with their tests (commits `443e07c`, `4ed72ad`,
`58a7d21` and `9f43945`; the coordinating agent read each of them line by line before it went in) and the
wording of the corrections it asked for, and none of the other changes. Another such agent had
reviewed the library in depth before.

| Gate | Decision | What it rests on |
|---|---|---|
| G2, the content: C1–C5 of §17.1, the README rules of §17.2, and whether each document serves its kind (§17.6) | Accepted | This review read the changelog as a user who updates from 5.1.1 and ran the changes that it announces with both versions on SQLite, PostgreSQL 17, MySQL 8 and MariaDB, together with the ways out that it names: they behave as written. The README, SECURITY.md, SPEC-001 and the decision records were compared with the code, and the corrections of that comparison are in this version word for word; the last ones, on cached results, the schema inspectors and replicas, change documents only. |
| G3: a manual review for P0 issues | Accepted, no P0 | The suite of 1550 tests passes on PostgreSQL 17 with MySQL 8.4 and with MariaDB 10.11, and on PHP 8.5 with MySQL, apart from the 23 tests of TLS, which had passed before the last corrections; 38 corrections were taken back one by one and tests failed for each, and when a session ended inside a transaction, or the answer to a commit was lost, the library never reported a commit that had not happened. The reviewer, an AI agent, wrote the first version of four of the corrections, for which its first decision had held the release, and had no part in the last eleven, which another agent wrote; the coordinator, a third agent, read every one of them line by line. |
| G4: the declared levels have evidence | Accepted | This review read the whole security map and checked the rows that this version changes (names, tenants, transactions, caches, types and TLS) against the code and on real servers. The 70 conformance tests, the ARFA 1.3 rules among them, pass, and so did the 23 tests of verified TLS, which CI skips, on PostgreSQL 17, MySQL 8.4 and MariaDB 10.11 with certificates made for the review; they ran before the last corrections, none of which touches TLS. |

The decision covers the commits after that revision as well: they add 5 corrections of documents in the reviewer's own words and this record,
and change nothing else.

This review did not repeat static analysis, coverage, mutation testing or the performance lanes, and it had no server with Kerberos. When the answer to a commit is lost, nobody knows whether the transaction is stored: the library says that the session was lost (6011), and the application checks. Two date texts that 5.1.1 read right stay refused and are named: 24:00:00 after a date, and an ordinal date such as 2026-331. Limits that are older than this version stay and are in the README, SPEC-001 or ADR-006: a cached result keeps only the last of two columns with one name, the schema inspector does not show the condition of an index, a replica can answer too early when the primary is a connection of another class, and the rule for names does not cover a PostgreSQL server that is built with another limit, a database in an encoding such as EUC_JP, or a session of MySQL in another charset than UTF-8.
