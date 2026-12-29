# ADR-002 — Middleware Decoration Pipeline

| Field  | Value      |
|--------|------------|
| Status | Accepted   |
| Date   | 2026-03-08 |

## Context

Cross-cutting concerns (logging, profiling, tenancy context, retry logic) must attach to database operations without modifying driver code. The ecosystem already has `kariricode/logging` and `kariricode/observability` but database packages cannot hard-depend on them.

## Decision

Adopt Doctrine DBAL 4's middleware pattern: each `Middleware` implements `wrap(Driver): Driver`, returning a decorated Driver that can intercept `connect()`, and the resulting `DriverConnection` can intercept `prepare()`, `exec()`, `beginTransaction()`, etc.

Middlewares are registered on `ConnectionFactory` and applied in LIFO order (first registered = outermost wrapper).

Four built-in middlewares ship with the package:
- `LoggingMiddleware` — accepts a `callable(string $sql, array $params, float $timeMs): void`
- `ProfilingMiddleware` — collects `QueryResult` VOs, exposes `getProfiles(): array`
- `TenancyMiddleware` — executes SQL on connect (e.g., `SET search_path TO ?`)
- `RetryMiddleware` — retries on `deadlock()` and `connectionLost()` (configurable max retries)

All use duck-typed callables or lightweight interfaces — zero hard dependency on ecosystem packages. Bridges (`LoggingBridge`, `ObservabilityBridge`) adapt the callables to real ecosystem packages when present.

## Alternatives Considered

1. **Event-based (PSR-14)** — Fire events before/after queries. Rejected: PSR-14 adds a hard dependency, and events are fire-and-forget — cannot modify the query or retry on failure.
2. **Aspect-Oriented (proxy generation)** — Generate proxies at compile time. Rejected: complex build step, incompatible with `final` classes per ARFA 1.3.
3. **Trait-based** — Mix in logging/profiling via traits. Rejected: violates composition-over-inheritance principle, not configurable at runtime.

## Consequences

**Positive:**
- Zero coupling to logging/observability packages
- Runtime-configurable middleware stack
- Same pattern as Doctrine DBAL 4 — familiar to PHP developers
- Each middleware is independently testable

**Negative:**
- Deep decoration chains can obscure stack traces (mitigated by exception conversion at each layer)
- Middleware ordering is critical — required order (outermost → innermost): Logging → Profiling → Retry → Tenancy → Driver. RetryMiddleware MUST wrap TenancyMiddleware so reconnections re-execute `SET search_path`. Ref: PostgreSQL §13.3.5 — advisory locks and schema paths are connection-scoped state that must be re-established on reconnect

## Amendment — 2026-12-28: a persistent session belongs to one tenant

PDO gives a persistent session to every connection of a process with the same connection string, account and pool name, also while another connection uses it. `TenancyMiddleware` moves the session that it gets, so two tenants need two sessions. It names the pool after the tenant and after the pool that the configuration asks for, as `TlsOptions` names one after the transport (ADR-018). The name is a hash, because PDO ignores a name that is a number and reads another one up to its first NUL.

- The statement that points the session at the tenant still runs on each connect: the application may have moved the session by hand. A session without a tenant goes back to the configured schema or database for the same reason. MySQL has no statement that goes back to no database, so a persistent session with neither a tenant nor a `database` is refused before the connect (6013).
- Each process keeps one session for each tenant that it served, until the process ends. The server needs that many connections.
- Two connections of the same tenant in one process still share a session, and its transaction, as PDO has it.

Rejected: refusing `PDO::ATTR_PERSISTENT` with the middleware, which works well with a few tenants; and moving a shared session before each statement, which costs a round trip and changes the schema under a transaction of the other connection.
