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
nothing. The section has no exception, not for security either: to the letter, the
promise would keep these faults until 6.0.0.

## Decision

5.2.0 refuses the inputs below and is a minor release. That is an exception that this
package makes itself: the Specification does not provide for it, so the CHANGELOG and
the README name it too. An input is refused when it is a security risk, or when what
came out of it was already wrong. A refusal without one of these reasons waits for
6.0.0: `2026/11/27`, which no server writes, is still a date. The public API only gains
elements.

For security:

| Input | Why it is refused | Failure |
|---|---|---|
| a request for TLS that the driver cannot apply: `sslmode` and the like for MySQL, `ATTR_SSL_VERIFY_SERVER_CERT` alone, for PostgreSQL the option of another client, such as `useSSL`, and any of them for a Unix socket | it was dropped, and the session opened without it | 6021 (ADR-018) |
| `sslpassword` | a stack trace of PHP would show it | 6021 (ADR-018) |
| a raw `#` in the DSN of a server | what follows it was lost, a request for TLS too | 6016 (ADR-018) |
| a `database` with a NUL byte and, on PostgreSQL, with `;`, `user=` or `password=` | the driver cannot carry it as one name | 6013 ([SECURITY.md](../../SECURITY.md#what-it-accepts)) |
| on PostgreSQL a tenant, a schema or a `database` of more than 63 bytes, and a tenant or schema `$user`; on MySQL and MariaDB a tenant or a `database` with a character beyond U+FFFF or a byte that is no UTF-8, and a `database` of more than 192 bytes of UTF-8 | the server takes it for another name | 6013 (SPEC-001 §3.3) |
| a tenant that is no string | it was read as no tenant | 6013 (ADR-002) |
| a persistent session of MySQL with neither a tenant nor a `database` | nothing can take it back from where it was left | 6013 (ADR-002) |
| a `charset` that is a list or ends with a line break | it is no name | 6019 ([SECURITY.md](../../SECURITY.md#what-it-accepts)) |

In a session in another charset than UTF-8, only PostgreSQL knows how many bytes a name
takes there. `TenancyMiddleware` counts three for each byte that is not ASCII, the most
that it can be, so a few long names that would fit are refused with the others.

For correctness:

| Input | What came out | Failure |
|---|---|---|
| a day, an hour or a second that does not exist, the zero date of MySQL, a `TIME` outside the day, and a text that does not say the whole day, or the hour of a `time` | another instant, or one that depended on the clock | 6120 (ADR-007) |
| a text that is no number, for `decimal` and `bigint` | that text | 6120 (ADR-007) |
| a number out of range, for `integer`, `smallint`, `float` and `ResultRow::int()` | another number, or `INF` | 6120 (ADR-007) |
| a word that `boolean` does not know, when it reads | `true` | 6120 (ADR-007) |
| a statement or a commit after a failure that undid the transaction, and a statement after DDL that committed it on MySQL and MariaDB | a write on its own, or success with nothing stored | 6060, 6062 (ADR-005) |
| a failure under a `PDO::ATTR_ERRMODE` that throws nothing | an empty result, or success | the exception of that failure (SPEC-001 §3) |
| a first column that is NULL, for `iterateKeyValue()` of a cached result | a key that no array has; without a cache it was refused | 6120 (SPEC-001 §2.2) |

Two texts are refused with the first row although 5.1.1 read them right: `24:00:00`
after a date, and an ordinal date such as `2026-331`. PHP gives them the warning that it
gives 31 February, and none of the databases writes them.

Other failures only change their class or code: `json`, `dateinterval` and, for a
text that 5.1.1 could not read either, such as `infinity` of PostgreSQL, the types of
dates throw 6120 in place of an exception of PHP; a wrong number of parameters is
6037, and a session that the server closed is 6011. The last two were 6039, or 6010
for a parameter that was missing on PostgreSQL (ADR-004).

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
- Some corrections of this version refuse nothing and change a result: a condition of
  the query builder applies as a whole (ADR-009), a write through the builder keeps
  later reads on the primary (ADR-006), a float keeps its digits, some dates, times and
  booleans get the value that the column holds (ADR-007), a cached result is read with
  one cursor (SPEC-001 §2.2), and the schema inspectors give indexes, keys and defaults
  as the server has them. *Before you update* names them all.

## References

- KaririCode Specification 4.11.0, §32.3.
- ADR-002, ADR-004, ADR-005, ADR-007 and ADR-018 of this package.
