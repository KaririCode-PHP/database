# ADR-019: Inputs refused since 5.2.0

**Status:** Accepted
**Date:** 2026-12-28
**Authors:** Walmir Silva

## Context

Specification 4.11.0 §32.3 promises that, within a major version, a method of an
`@api` type accepts what it accepted and adds no exception that it does not
document. 5.1.1 accepted some inputs and made something else of them, without a
word: a session with less protection than its configuration asked for, a value
that was not the one in the column, or a commit that reported success and stored
nothing. To the letter, the promise would keep these faults until 6.0.0.

## Decision

5.2.0 refuses the inputs below and is a minor release. They are its exceptions to
§32.3. It accepts everything else that 5.1.1 did, and the public API only gains
elements.

For security:

| Input | Why it is refused | Failure |
|---|---|---|
| a request for TLS that the driver cannot apply: `sslmode` and the like for MySQL, `ATTR_SSL_VERIFY_SERVER_CERT` alone, any of them for a Unix socket of PostgreSQL | it was dropped, and the session opened without it | 6021 (ADR-018) |
| `sslpassword` | a stack trace of PHP would show it | 6021 (ADR-018) |
| a raw `#` in the DSN of a server | what follows it was lost, a request for TLS too | 6016 (ADR-018) |
| a `database` with a NUL byte and, on PostgreSQL, with `;`, `user=` or `password=` | the driver cannot carry it as one name | 6013 ([SECURITY.md](../../SECURITY.md#what-it-accepts)) |
| on PostgreSQL a tenant, a schema or a `database` of more than 63 bytes, and a tenant or schema `$user`; on MySQL and MariaDB a `database` of more than 192 bytes of UTF-8 | the server takes it for another name | 6013 (SPEC-001 §3.3) |
| a tenant that is no string | it was read as no tenant | 6013 (ADR-002) |
| a persistent session of MySQL with neither a tenant nor a `database` | nothing can take it back from where it was left | 6013 (ADR-002) |
| a `charset` that is a list or ends with a line break | it is no name | 6019 ([SECURITY.md](../../SECURITY.md#what-it-accepts)) |

For correctness:

| Input | What came out | Failure |
|---|---|---|
| a date or time that does not exist, the zero date of MySQL, a `TIME` outside the day, and spellings that no server writes | another instant, or the guess of PHP's parser | 6120 (ADR-007) |
| a text that is no number, for `decimal` and `bigint` | that text | 6120 (ADR-007) |
| a number out of range, for `integer`, `smallint`, `float` and `ResultRow::int()` | another number, or `INF` | 6120 (ADR-007) |
| a word that `boolean` does not know, when it reads | `true` | 6120 (ADR-007) |
| a statement or a commit after a failure that undid the transaction | a write on its own, or success with nothing stored | 6060, 6062 (ADR-005) |
| a failure under a `PDO::ATTR_ERRMODE` that throws nothing | an empty result, or success | the exception of that failure (SPEC-001 §3) |

Other failures only change their class or code: `json` and `dateinterval` throw
6120 in place of an exception of PHP, a wrong number of parameters is 6037, and a
session that the server closed is 6011; the last two were 6039 (ADR-004).

A later 5.x release refuses another input only for one of these two reasons, and
adds its row here.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Release this version as 6.0.0 | many applications take a major release late, and 6.0.0 has removals of its own (ADR-017) |
| Keep the old reading and log a warning | by the time someone reads the log, the wrong value is stored |
| An option that brings the old reading back | it would be a switch that turns a protection off |

## Consequences

- An application that relied on one of these inputs gets an exception after a
  minor update. *Before you update* in the CHANGELOG says what to write instead.
- Two corrections of this version refuse nothing: a condition of the query builder
  applies as a whole (ADR-009), and a float keeps its digits (ADR-007).

## References

- KaririCode Specification 4.11.0, §32.3.
- ADR-002, ADR-004, ADR-005, ADR-007 and ADR-018 of this package.
