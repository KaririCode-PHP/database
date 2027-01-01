# ADR-005 — Savepoint-Based Nested Transactions

| Field  | Value      |
|--------|------------|
| Status | Accepted   |
| Date   | 2026-03-08 |

## Context

Application code frequently needs nested transactional boundaries: a service method wraps its work in a transaction, but is called from a controller that also wraps in a transaction. Without savepoint support, the inner `beginTransaction()` either fails or silently becomes a no-op.

## Decision

`DefaultConnection` tracks a `transactionNestingLevel: int`. The first `beginTransaction()` issues a real `BEGIN`. Subsequent calls create a `SAVEPOINT kariricode_sp_{level}`. `commit()` at depth > 1 releases the savepoint; at depth 1 issues real `COMMIT`. `rollBack()` at depth > 1 rolls back to the savepoint; at depth 1 issues real `ROLLBACK`.

If the platform does not support savepoints (`$platform->supportsSavepoints() === false`), nested `beginTransaction()` throws `PlatformException::savepointsNotSupported()` rather than silently ignoring.

## Alternatives Considered

1. **Silent nesting (Laravel model)** — Increment counter, only real BEGIN/COMMIT at outermost level. Rejected: inner rollback silently ignored, data corruption risk.
2. **Flat transactions only** — Throw on nested `beginTransaction()`. Rejected: breaks composability of service methods.
3. **Two-phase commit** — Distributed transaction protocol. Rejected: out of scope for single-database DBAL.

## Consequences

**Positive:**
- Inner rollback truly rolls back inner work without affecting outer transaction
- Composable transactional service methods
- Explicit failure on unsupported platforms (no silent data loss)

**Negative:**
- Savepoint naming must be unique per connection (solved: counter-based naming)
- Performance overhead: ~0.1ms per savepoint operation (negligible)

## Failure-boundary clarification

A driver that rejects `BEGIN` or `SAVEPOINT` must not advance the tracked
depth. The transaction wrapper owns only the boundary it opens: an exception
from the begin notification must clean up that boundary, but a notification
failure after a successful commit or savepoint release must not roll back
the caller's transaction. Lifecycle listener failures still propagate.
An error from a post-commit listener does not imply that the write was
rolled back; callers must not retry the effect blindly. See ADR-013.

## Amendment — 2026-12-28: a transaction that the server ends

The nesting level counted the calls of the application, so it was wrong as soon
as the server ended the transaction by itself. The connection now asks what the
server did, and after any failure one of two things is true: the transaction of
the caller is intact, or nothing of it is stored and the connection says so.

| What ended it | How the connection knows |
|---|---|
| a deadlock, a lost session | the failure says it |
| another failed statement on MySQL or MariaDB, such as a lock timeout or DDL | `DO 0`, and then the state that the server sends back |
| DDL that succeeded on MySQL or MariaDB, `COMMIT` or `ROLLBACK` written as SQL | the state that the server sends with each answer |
| a failure that comes with the rows, after the answer to the statement, on a session that does not buffer them | the read that meets it |
| the same, when nobody reads that far, or a failure after the first result of a `CALL`: PDO drops both | on MySQL and MariaDB, `DO 0` before what follows |
| a failed statement or `lastInsertId()` on PostgreSQL, after which `COMMIT` rolls back and reports success | `SELECT 1` before the commit |
| a commit that the server refuses | the state after it; SQLite keeps the transaction open |

A failure counts wherever the server gives it: in a statement, among its rows, in
`lastInsertId()`, in `setTransactionIsolation()` or in a `ping()` that only
answers false.

PDO drops two failures that the connection does not find either:

- one that undoes a single statement, such as a duplicate key, after the first
  result of a procedure on MySQL or MariaDB: the rest of the transaction is stored;
- an error among rows that nobody read on PostgreSQL, when `PDO::ATTR_PREFETCH` is
  0, which PHP 8.5 made possible: `COMMIT` rolls back and reports success. PDO does
  not tell that the option is set, and the question would cost every other commit
  a round trip.

So let a procedure return its rows last, and read each result to its end with that
option.

Rules, for `transactional()` and for calls by hand:

1. `transactionNestingLevel()` is 0 and `isTransactionActive()` is false as soon
   as the end is known.
2. Until each open boundary is ended, a statement, savepoint, lock, begin or
   commit is refused with 6060, and the failure that ended the transaction is its
   previous exception. Otherwise a statement would commit by itself. `ping()`,
   `releaseAdvisoryLock()` and `setTransactionIsolation()` stay allowed.
3. `rollBack()` ends a boundary without an exception, so the usual `catch` works.
   `transactional()` ends its own and passes on the first failure. A failure
   while rolling back does not replace it, nor does one of a listener.
4. A commit by hand that the server refuses ends the transaction, and one
   `rollBack()` after it does nothing. On SQLite the transaction is still open
   and `rollBack()` rolls it back.
5. When a savepoint cannot be rolled back, the whole transaction is.
6. The commit of a PostgreSQL transaction in which the caller caught an error
   outside a savepoint is refused with 6062, unless no statement had succeeded
   before the error, when nothing is lost.
7. Boundaries that a callback left open end with it. A callback that ended its
   own boundary by hand knows that it is over: until it opens another one, each
   statement is stored by itself. Without one at its end the caller gets 6060.
8. `TransactionRolledBack` is dispatched once, at level 0, when the last boundary
   ends, and only when the server is known to have rolled back.

On MySQL and MariaDB, DDL commits what came before it. Nothing can undo that: the
connection only refuses what would follow. Keep DDL out of transactions there.

Rejected: opening a new transaction for the caller (the first writes are gone);
reading only the state that the driver keeps (after an error, mysqlnd still has
the old one); and a question after every statement, which costs each of them a
round trip, when only a `CALL`, several statements in one or an unbuffered result
can fail after the answer. `ROW_COUNT()`, `FOUND_ROWS()` and `SHOW WARNINGS`
describe the question when they follow one of those. The connection knows the
statements that end with their first result by their first word, after any
comment; another one, such as `SET`, counts as a `CALL`. A `;` between quotes
starts no second statement, unless there is a backslash between quotes too,
whose meaning depends on the `sql_mode`.

## Amendment — 2027-01-01: a callback that ends its own transaction

A callback of `transactional()` stores all of its writes or none. After a `commit()` or
`rollBack()` of its own, each of its statements was stored by itself, and the caller got
6060 although it was. The statement itself is now refused with 6060, and runs again when
the callback has begun another transaction. A callback that works in batches calls
`transactional()` for each of them.
