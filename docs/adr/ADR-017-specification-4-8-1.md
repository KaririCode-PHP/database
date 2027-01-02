# ADR-017: Specification 4.8.1 — typed failure data, families, names and instruction lanes

**Status:** Accepted
**Date:** 2026-12-17
**Authors:** Walmir Silva

## Context

Specification 4.7.0 states the shape of a failure class (§8.4, E-073, E-074)
and the family it takes (E-075, E-076), and counts an inline override as a
suppression (E-077); 4.8.0 forbids names that contradict their declarations
(§18, E-089), names tests by behaviour (§19.8) and asks a component on the
request path for instruction lanes (§13.4, E-078); §17.5 asks for English
prose. 5.0.0 already gave its failures private constructors and fixed texts,
and met the rest in part:

- **Data in the text.** `PlatformException::unsupportedFeature()` and
  `TypeConversionException::conversionFailed()` wrote the feature and the
  types into the message only.
- **Families.** The application's code or its migrations name a table and a
  column, so a missing one is a fault of the setup (E-076); `SchemaException`
  was `NotFound`, a fault of the request's caller. `QueryException` and
  `TransactionException` mix misuses of the calling code (a syntax error 6030,
  a parameter count 6037, a builder state 6040, no active transaction 6060)
  with faults of the server, and `TypeConversionException` serves both
  directions of a conversion: one class cannot take two families.
- **Shape.** Each class carries several codes.
- **Names.** `ExpressionBuilder::isNull()` and `isNotNull()` ask a question
  and return SQL; `Platform::setTransactionIsolationSql()` reads as a setter
  and returns SQL.
- **Overrides.** Of seven inline `@var` tags, six named no tool limitation.
- **Prose.** About sixty comments of `src/` and `tests/` were in Portuguese.
- **Speed.** An application queries its database while it serves requests,
  and no lane kept the speed of a query or of the query builder.

Within 5.x the promise of §32.3 covers the classes a caller catches, their
families, the methods of `ExpressionBuilder` and the `Platform` contract,
which third-party platforms implement.

## Decision

1. **Typed data.** `PlatformException::$feature`,
   `TypeConversionException::$phpType` and `$dbType`, set by their named
   constructors.
2. **Families.** `SchemaException` implements `Configuration` and keeps
   `NotFound` until 6.0.0; `Category::of()` of kariricode/exception reads
   `Configuration` first. 6.0.0 gives each failure a class of its own, so the
   misuses of `QueryException` and `TransactionException` become
   `Configuration` and the two directions of a conversion part.
3. **Names.** `ExpressionBuilder::nullCondition()` and `notNullCondition()`
   replace `isNull()` and `isNotNull()`, which are deprecated.
   `setTransactionIsolationSql()` is deprecated in the contract and the three
   platforms and renamed `transactionIsolationSql()` in 6.0.0: adding a method
   to the contract in 5.1.0 would break a platform that implements it.
4. **Overrides.** Each inline `@var` names its limitation: PDO's stubs type
   `fetch()` and `fetchAll()` without the shape that the fetch mode fixes, and
   the analysers do not narrow through `array_filter()`.
5. **Prose.** The comments of `src/` and `tests/` are in English.
6. **Lanes.** `devkit.php` declares `database-query`, 200 parameterized
   SELECTs on an in-memory SQLite table through the whole connection stack,
   and `database-builder`, 500 SELECTs built with a join, conditions, named
   parameters, an order and a limit, counted with OPcache with and without the
   JIT. Each reads what it builds (E-094) and turns the cycle collector off.
   `tests/Conformance/ExceptionShapeTest.php` lists the codes per class, the
   adapters of the driver boundary and the deprecated names, so a new
   deviation fails.

## Measurement

Counted by `kcode perf:cachegrind --update-baseline` (Devkit 1.9.0) on PHP
8.4.28, one steady pass; two later runs counted the same instructions:

| Lane | Instructions |
|---|---|
| `database-query/opcache` | 8,465,010 |
| `database-query/jit` | 7,730,766 |
| `database-builder/opcache` | 12,513,592 |
| `database-builder/jit` | 9,850,907 |

The query lane counts SQLite's own instructions too, so it gates the stack and
the engine of the PHP build together.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Split the classes in 5.1.0 | a `catch (QueryException)` written against 5.0 would miss the new classes |
| Add `transactionIsolationSql()` to the contract now | breaks every platform that implements the contract outside this package |
| Time the queries | §13.4: times move between runs; the instruction count decides |

## Consequences

- A handler reads the feature and the types without parsing a message, and a
  missing table reads as a fault of the setup at every edge.
- Until 6.0.0, `SchemaException` implements two families and the deprecated
  names stay; the conformance tests list them.
- CI does not install Valgrind: the gate runs where it is installed, and the
  quality record states where it ran.

## Amendment — 2027-01-02: a class for each failure

6.0.0 completes decisions 2 and 3, and settles what they left open:

- **One final class for each code**, 36 of them, each with one family and a
  private constructor. A `catch` names the failure and needs no code.
- **The old names stay, as interfaces** that group the classes. PHP says nothing
  of a `catch` whose class does not exist, so removing a name would let a failure
  pass its handler in silence. `QueryException` declares `$sqlState`, and
  `TypeConversionException` declares `$phpType` and `$dbType`.
- **A named constructor for each rule.** 6013, 6016 and 6040 had one text for
  several rules; now each rule has its own text, such as the 63 bytes of a name
  on PostgreSQL.
- **Families.** What a change of the code, of the schema or of the setup ends is
  `Configuration`, and what the server or its data causes is `Runtime`. Two codes
  could be read either way. 6041, a row without a column that the code asks for,
  and 6102, an inspector on a connection without a database, are `Configuration`:
  a second try gives the same answer until the code or the setup changes. 6038
  and 6039 stay `Runtime`, because the driver does not say whose fault they are.
- **Two directions of a conversion.** 6120 is left for a value that was read, a
  fault of the data (`Runtime`). The new 6122 is a value that the calling code
  gives and the type does not write (`Configuration`).
- **6021 joins `ConfigurationException`**, as the other parameters of a
  connection do. `$feature` is only on 6080: the names of the other three classes
  of `PlatformException` say the feature.
- **6014, 6061 and 6084 are gone.** No release has thrown them, and §8.4 asks for
  a class for each failure that a component raises. A minor version can add a
  class, and only a major one can take it away. The numbers are not used again.
- **Names.** `transactionIsolationSql()` is in the `Platform` contract, and the
  deprecated methods are gone.

`ExceptionShapeTest` lists no exception to the shape and no deprecated name any
more. Rejected:

- **One class with several codes.** §8.4 refuses it, and a handler has to compare
  numbers.
- **A class for each rule.** The same person fixes the two rules of 6016 in the
  same place, and the text says which one it was.
- **The family of 5.x for 6030, 6037, 6040 and 6060.** It would break nothing, but
  it blames the server for a syntax error, and a second try does not end one.

## References

- KaririCode Specification 4.8.1, §8.4, §13.4, §17.5, §18, §19.8, §32.3;
  errata E-073 to E-078, E-089, E-091, E-094.
- ADR-004 (exception conversion) and ADR-016 (toolchain) of this package.
