<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * A configured name leads to no database, or to another one: the server
 * does not have it, or would cut or replace the name. Such a name, of a
 * database, a schema or a tenant, is refused before it is sent, so that no
 * session opens in the data of someone else.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6013. It implements ConfigurationException, so a
 * catch of that name takes it.
 *
 * Preconditions: none; instances come only from the named constructors
 * (the constructor is private).
 *
 * Thread-safety: immutable after construction.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Platform\PostgreSqlPlatform;
 * use KaririCode\Database\Exception\DatabaseNotFoundException;
 * use KaririCode\Database\ValueObject\PlatformVersion;
 *
 * $postgreSql = new PostgreSqlPlatform(new PlatformVersion('postgresql', 16));
 * try {
 *     $postgreSql->getSetSchemaPathSql(str_repeat('tenant_', 10));   // the server would read another name
 * } catch (DatabaseNotFoundException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->getCode() === 6013);
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-002, ADR-004, ADR-019; SPEC-001 §12
 * (code 6013).
 *
 * @see https://www.postgresql.org/docs/current/sql-syntax-lexical.html#SQL-SYNTAX-IDENTIFIERS
 * @since 6.0.0
 *
 * @api
 */
final class DatabaseNotFoundException extends \RuntimeException implements ConfigurationException
{
    private function __construct(string $rule, ?\Throwable $previous = null)
    {
        parent::__construct(message: '[DB_6013] ' . $rule, code: 6013, previous: $previous);
    }

    public static function onServer(?\Throwable $previous = null): self
    {
        return new self('The configured database does not exist on the server.', $previous);
    }

    public static function nameNotSentWhole(): self
    {
        return new self('The driver or the server would cut or change the name of the database on the way.');
    }

    public static function nameOver63Bytes(): self
    {
        return new self('PostgreSQL uses the first 63 bytes of a name only, and this one is longer.');
    }

    public static function schemaNamedAfterAccount(): self
    {
        return new self('PostgreSQL reads "$user" as the schema that is named after the account.');
    }

    public static function characterMySqlDrops(): self
    {
        return new self('MySQL keeps only the characters of UTF-8 up to U+FFFF in a name.');
    }

    /** $previous names the type of what the resolver gave. */
    public static function tenantNotAString(?\Throwable $previous = null): self
    {
        return new self('The resolver of the tenant gave a value that is no string.', $previous);
    }

    public static function withoutTenantOrDatabase(): self
    {
        return new self('A persistent session of MySQL needs a tenant or a configured database to go back to.');
    }
}
