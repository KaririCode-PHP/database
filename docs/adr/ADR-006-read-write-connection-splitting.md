# ADR-006 — Read/Write Connection Splitting

| Field  | Value      |
|--------|------------|
| Status | Accepted   |
| Date   | 2026-03-08 |

## Context

Production deployments commonly use read replicas to scale SELECT workloads. The DBAL should support transparent query routing without requiring consumer code to manage multiple connections explicitly.

## Decision

`ReadWriteConnection` is a decorator that holds a write `Connection` and one or more read `Connection` instances. Routing rules follow the Doctrine DBAL 4 `PrimaryReadReplicaConnection` semantics (confirmed by Symfony docs §"How to Use Doctrine DBAL" and Symfony AI issue #1283, Dec 2025):

- `executeQuery()` → random read replica (if no prior write and no active transaction)
- `executeStatement()` → write primary (always; forces primary-only mode)
- `beginTransaction()` → **forces primary-only mode** for ALL subsequent operations (including SELECTs) until the outermost transaction ends. This ensures transactional isolation.
- After any write or transaction, the connection enters **sticky mode** — all subsequent operations route to primary for the remainder of the request lifecycle
- `ensureConnectedToPrimary(): void` — explicit override for read-after-write scenarios (e.g., sequence generators; ref: Doctrine ORM issue #9225)
- `ensureConnectedToReplica(): void` — explicit reset to replica (use with caution — only outside transactions)

**Transaction invariant:** Within a `beginTransaction()`...`commit()`/`rollBack()` block, ALL operations go to the primary. Period. This prevents stale reads, ensures transactional isolation, and avoids the Doctrine ORM issue #9225 where sequence reads fail on read-only replicas.

Read replicas are selected via round-robin or random strategy (configurable).

## Alternatives Considered

1. **Manual connection selection** — `$manager->get('read')` / `$manager->get('write')`. Rejected: leaks infrastructure concerns into application code.
2. **SQL parsing** — Parse each query to detect SELECT vs INSERT. Rejected: expensive, fragile (CTEs, stored procedures), false positives.
3. **Always primary** — No splitting. Rejected: doesn't address the common scaling need.

## Consequences

**Positive:**
- Transparent to consumer code — same `Connection` interface
- Sticky mode prevents stale reads after writes
- Configurable strategy per connection

**Negative:**
- Sticky mode means most request lifecycles end up on primary after first write
- Replica lag is invisible — stale reads possible in non-sticky mode

## Amendment — 2026-12-28: a transaction that the server ended

Until the caller has ended each boundary of such a transaction, reads stay on the primary, which refuses them, and `ensureConnectedToReplica()` changes nothing (ADR-005). A replica would have answered in the middle of a failed operation.

## Amendment — 2026-12-29: a write through the query builder

`createQueryBuilder()` gives a builder whose `executeStatement()` runs through this connection, so it counts as a write and starts the sticky mode. Its reads go to the primary, as before, and start nothing. Until 5.1.1 the builder was that of the primary: this connection did not see its writes, and a replica could answer the next read without them. A primary that is no `DefaultConnection` still gives the builder that it makes, and those writes are not seen. Nor is it seen that the server ended a transaction of such a primary, so with `sticky: false` a replica answers a read then.

## Erratum — 2026-12-29: the choice of a replica has no strategy to configure

*Decision* says that the replicas are selected via a configurable round-robin or random strategy, and *Consequences* counts that among the advantages. No published version has it. `ReadWriteConnection` picks one replica at random on the first read and keeps it for as long as the object lives, also after `ensureConnectedToReplica()` (SPEC-001 §4.3). With an object for each request the reads spread over the replicas; a worker that keeps the object reads from one of them.

## Amendment — 2027-01-01: a primary of another class

`ReadWriteConnection` asked its two questions, whether the primary refuses statements and
which builder lets it see the writes, of a `DefaultConnection` only. Behind a decorator of
the application, or another `ReadWriteConnection`, a write through the builder was not
seen, and a replica answered after the server had ended the transaction. The contract
`PrimaryConnection` holds both questions, and any class can implement it.
