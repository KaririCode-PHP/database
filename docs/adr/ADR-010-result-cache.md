# ADR-010 — Result Cache with PSR-6

| Field  | Value      |
|--------|------------|
| Status | Accepted   |
| Date   | 2026-03-08 |

## Context

Doctrine DBAL has `executeCacheQuery()` with `QueryCacheProfile` since v2.x — any SELECT can be cached with configurable TTL. Laravel has no DBAL-level cache. Our design v2 had zero caching, which is the single biggest gap versus Doctrine for read-heavy workloads.

## Decision

Add `executeCacheQuery(string $sql, array $params, array $types, CacheProfile $cache): Result` to the Connection contract. `CacheProfile` is a readonly VO holding `ttl`, `key` (optional), and `cache` (PSR-6 pool). On cache hit, `CachedResult` wraps the deserialized array. On miss, materializes `fetchAllAssociative()`, stores, and wraps.

Cache key auto-generation: `sha256(sql . serialize(params) . serialize(types))`. This avoids Doctrine's documented pitfall (issue #2391) where shared keys accumulate stale entries.

Bridge: uses `kariricode/cache` when available, otherwise any PSR-6 `CacheItemPoolInterface`.

## Alternatives Considered

1. **Middleware-based caching** — Cache at the middleware layer. Rejected: middleware cannot distinguish cacheable SELECTs from non-cacheable writes without SQL parsing.
2. **Query builder method** — `$qb->cache(300)->executeQuery()`. Rejected: not all queries go through QueryBuilder.
3. **No cache** — Let consumers cache manually. Rejected: Doctrine's 544M downloads prove this is a must-have.

## Consequences

**Positive:** Parity with Doctrine. Composable with `kariricode/cache`. Per-query TTL.
**Negative:** Cache invalidation is consumer's responsibility (no automatic invalidation on writes).

## Amendment — 2026-12-28: the default key knows the connection

The store is a PSR-16 `CacheInterface` since 4.3.0 (ADR-015), not a PSR-6 pool.

The default key held the SQL, the parameters and their types. Two connections
that shared a store shared the entry too, whatever database, user or tenant they
were opened for: with `TenancyMiddleware` on PostgreSQL 16, the second tenant
read the rows of the first. The key now holds the scope of the connection as
well: its driver, server, database, user and charset, and the schema of
`TenancyMiddleware`. `ConnectionFactory` gives it to the connection when it
opens.

The connection does not see a later `SET search_path`, `USE` or session
variable, and asking the server before each cached query would undo the cache.
An application that serves several tenants on one session gives each tenant its
own store (kariricode/tenancy decorates one) or its own `key`.

The replicas of a `ReadWriteConnection` are different servers, so each keeps its
own entry unless the profile names a `key`. An SQLite database in memory belongs
to one connection, so its scope holds a random value and nothing else reads its
entries.

While a transaction is open on the session, `executeCacheQuery()` stores nothing.
What the session sees there may be undone, and the other connections of the store
would read it; or it is older than what another session has committed since the
transaction began. The handle of PDO knows of a transaction written as SQL too. An
entry that is there is still read, as outside a transaction, so after a write of
its own the transaction asks with `executeQuery()`. Keeping the rows until the
commit was rejected: by then they may be older than an entry that another session
has stored or deleted.

Invalidation stays with the application, which needs the key for it:
`DefaultConnection::resultCacheKey(string $sql, array $params, array $types, CacheProfile $cacheProfile)`
returns the one that `executeCacheQuery()` uses for the same arguments.
`CacheProfile::generateCacheKey()` does not know the connection, so without the
scope it gives the key of no entry. Delete after the commit: before it, another
session can store the old rows again.

## Amendment — 2027-01-01: every column of a result

The store held associative rows, which keep the last of two columns with one name, so
`fetchOne()`, `fetchNumeric()` and the reads by a key gave another value than the query. An
entry now is `['columns' => names, 'rows' => lists]`. One of another shape, such as those
that 5.x stored, is a miss, and the query fills it again.
