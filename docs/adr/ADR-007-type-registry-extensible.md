# ADR-007 — Extensible Type Registry

| Field  | Value      |
|--------|------------|
| Status | Accepted   |
| Date   | 2026-03-08 |

## Context

Database columns store data in vendor-specific representations (MySQL `TINYINT(1)` for booleans, PostgreSQL `JSONB` for JSON). PHP applications need automatic conversion between database and PHP representations. The set of types is not fixed — applications frequently need custom types (Money, PostalCode, Enum mappings).

## Decision

`TypeRegistry` is a `final` class holding a `array<string, TypeConverter>` map. It ships with 14 built-in converters covering all common SQL types (see SPEC-001 §8.1). Custom types are registered via `$registry->register(string $name, TypeConverter $converter)`.

Each `TypeConverter` implements three methods:
- `convertToDatabaseValue(mixed $value, Platform $platform): mixed`
- `convertToPhpValue(mixed $value, Platform $platform): mixed`
- `getSqlDeclaration(array $column, Platform $platform): string`

The Platform parameter allows type converters to emit dialect-specific SQL (e.g., `JSONB` on PostgreSQL, `JSON` on MySQL).

Type converters are `final readonly` classes — pure functions with no state.

## Alternatives Considered

1. **Annotation-based type mapping** — Declare types via PHP attributes on entity properties. Rejected: that's ORM-level mapping, not DBAL-level type conversion.
2. **Global singleton registry** — One static registry for the process. Rejected: prevents per-connection type customization, not thread-safe.
3. **No type system** — Return raw PDO values. Rejected: forces type conversion code throughout consumer packages.

## Consequences

**Positive:**
- ORM can register domain-specific types (Money, Email) at the DBAL level
- Platform-aware SQL generation for schema operations
- Stateless converters are trivially testable

**Negative:**
- Custom types must handle all 3 platforms (or throw `PlatformException::unsupportedFeature()`)

## Amendment — 2026-12-28: a text that is no value of its type

The built-in types no longer hand a text to PHP's own parsers and return whatever comes back. `date`, `datetime`, `datetimetz` and `time` read what PostgreSQL (with the `ISO` DateStyle, its default), MySQL, MariaDB and SQLite write, and refuse a day or an hour that does not exist, MySQL's zero date, `infinity` and free text. A text column may hold another spelling, such as `20261127`, `2026/11/27`, `2026-1-5`, `@1764238272`, `10:11:12 AM` or a zone by name. PHP's parser still reads those, as in 5.1.1, but only when the text says the whole day, or the hour of a `time`, and PHP reports no error and no warning: otherwise it takes the rest from the clock, or moves 31 February to 3 March. It reads `01/02/2026` as the second of January, so PostgreSQL needs its default `DateStyle`. `24:00:00` after a date and an ordinal date such as `2026-331` get the same warning as 31 February and are refused with it (ADR-019). `decimal` and `bigint` take numbers, and `decimal` also `NaN` and `Infinity` of PostgreSQL. `float` refuses a text beyond its range, `boolean` knows the words of PostgreSQL, and `json` and `dateinterval` refuse what they cannot read. Each refusal is `TypeConversionException` 6120, whose message names the types and not the value; the exception of PHP is left out, since its message repeats the text. `uuid` passes a text through: PostgreSQL checks it, and elsewhere the application does.

Rejected: NULL for a zero date, because a caller could not tell it from a missing one. The `string` type reads such a column.

## Amendment — 2026-12-28: a float keeps its digits

A float becomes the shortest text that gives the same float back, as `json_encode()` writes it by default: when it is bound as text, in the types that return text, in a document of `json`, as an array key and in the key of a cached result. A cast of PHP keeps the digits of the setting `precision`, 14 by default, so an amount of 15 digits lost the last one. `json_encode()` follows `serialize_precision`, so `json` sets it to -1 while it encodes, when it has another value. PostgreSQL, MySQL, MariaDB and SQLite take this text in numeric and double columns, with the exponent of a very large or small number too.

Rejected: 17 digits for each float, because 19.9 would become 19.899999999999999; a fixed number of decimals, because small numbers would become zero; and the settings of PHP, because two processes would store two values.

## Amendment — 2027-01-01: one spelling for a date, the same words for a boolean

- `date`, `datetime`, `datetimetz` and `time` read what the databases write and refuse any
  other text (6120). PHP's parser read the rest: it takes `01/02/2026` for 2 January, also
  where the day comes first, and moves `Sat, 27 Nov 2026`, a Friday, to the 28th. An
  application registers a type for a column with a format of its own (README).
- `boolean` writes by the words that it reads. Every text but `''` and `'0'` was true,
  `'false'` too; a word that it does not know is refused in both directions.
