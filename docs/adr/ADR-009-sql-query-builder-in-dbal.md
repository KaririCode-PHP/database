# ADR-009 — SQL Query Builder in DBAL Layer

| Field  | Value      |
|--------|------------|
| Status | Accepted   |
| Date   | 2026-03-08 |

## Context

Both KaririCode\ORM and KaririCode\DataFlow need to construct SQL queries programmatically. Without a shared query builder in the DBAL, both packages reimplement fluent SQL generation independently — exactly the duplication that `kariricode/database` exists to prevent.

The initial design (v1) placed query builder as a non-goal, claiming it was "tightly coupled to entity model." Critical review (ISSUE-003) identified this as factually incorrect: a basic SQL query builder (`SELECT`/`INSERT`/`UPDATE`/`DELETE` with `WHERE`/`JOIN`/`ORDER BY`/`LIMIT`) is entity-agnostic — it manipulates SQL strings and parameter bindings, nothing more.

## Decision

`kariricode/database` includes `SqlQueryBuilder` — an entity-agnostic, dialect-aware SQL query builder. It provides fluent methods for constructing SQL statements, delegates dialect differences (LIMIT/OFFSET syntax, identifier quoting) to the Platform, and binds parameters safely.

The ORM extends this builder with entity-aware features (DPO hydration, relation loading, attribute-based column mapping). DataFlow uses it directly for ETL query construction.

Access via factory: `$conn->createQueryBuilder(): QueryBuilder`.

**Scope of the DBAL query builder:**
- SELECT, INSERT, UPDATE, DELETE statements
- WHERE, AND WHERE, OR WHERE with positional/named parameters
- JOINs (INNER, LEFT, RIGHT)
- GROUP BY, HAVING
- ORDER BY, LIMIT/OFFSET (dialect-aware via Platform)
- Expression builder for composing AND/OR predicates
- Parameter binding with type safety

**NOT in scope (ORM responsibility):**
- Entity hydration, DPO output
- Relation eager/lazy loading
- Identity map, change tracking, Unit of Work

## Alternatives Considered

1. **Query builder only in ORM** — DataFlow V3.1 already had `FluentQueryBuilder` without entities. Placing it only in ORM forces DataFlow to either depend on ORM (circular risk) or reimplement. Rejected.
2. **String concatenation in consumers** — Let consumers build SQL manually. Rejected: SQL injection risk, no dialect awareness, duplicated LIMIT/OFFSET handling.
3. **Full expression language** — A complete SQL AST parser/generator. Rejected: scope creep; Doctrine abandoned this approach in DBAL 4 in favor of simple string-based builder.

## Consequences

**Positive:**
- Single query builder implementation for the ecosystem
- ORM extends (not replaces) — clean layering
- DataFlow uses directly without ORM dependency
- Dialect differences centralized in Platform

**Negative:**
- Larger DBAL package surface (+3 files, ~500 LOC)
- Must resist scope creep — entity-aware features MUST stay in ORM

## References

- Doctrine DBAL 4.4: `Doctrine\DBAL\Query\QueryBuilder` lives in DBAL, not ORM
- Doctrine DBAL docs — "SQL Query Builder": "QueryBuilder class is responsible to dynamically create SQL queries."
- DataFlow V3.1 — `FluentQueryBuilder` (entity-agnostic, no ORM dependency)
- Fowler (2002) — *PoEAA* §11 — "Query Object" pattern: "An object that represents a database query"

## Amendment — 2026-12-28: a predicate applies as a whole

The builder joined the predicates as they were written. SQL reads `AND` before `OR`, so one with an `OR` of its own applied only in part, and the predicates beside it did not limit the rest.

With more than one predicate, each that has `OR`, `XOR` or `||` at its top level now gets parentheses. So does one that has them somewhere and cannot be read without the dialect: a backslash in a text, `$`, `[` or a comment mean one thing to one server and another to the next, and parentheses change nothing where they are not needed. Every other predicate keeps its text, and so does one alone, so the SQL of other queries is the same byte for byte. `CompositeExpression` treats the parts of a group in the same way.

A text that closes more parentheses than it opens stays as it is. The server refuses it, and parentheses around it would have made it valid.

The calls keep their order: `where(A)->orWhere(B)->andWhere(C)` is still `A OR B AND C`, which means `A OR (B AND C)`.

Rejected:

- **Parentheses around every predicate.** Simpler, but the SQL of each query with two of them changes, and with it whatever is kept by the text of a statement.
- **Grouping what the earlier calls gave**, as Doctrine DBAL does, so that the example means `(A OR B) AND C`. Queries that are right today would find other rows; that is for 6.0.0 to decide.

## Amendment — 2027-01-01: the parameters of an inner query

- `with()`, `union()` and `addUnion()` took the SQL of another builder and left its
  parameters behind. A forgotten one was an error of the servers, but NULL on SQLite, and
  the result was wrong without an error. `TakenQuery` now brings the values and their types.
- Both builders call their first parameter `:dcValue1`, and two queries may use one name
  for two values, so every parameter of the inner one gets a new name (`:dcInner1`). A
  placeholder without a value in the inner builder keeps its name, for the outer one.
- A builder with positional parameters cannot take them (6037): PDO reads "?" or names in
  one statement, not both.
