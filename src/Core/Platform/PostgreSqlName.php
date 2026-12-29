<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Platform;

use KaririCode\Database\Exception\ConfigurationException;

/**
 * A name that chooses the data on PostgreSQL: the schema of a tenant, or a
 * database. The server takes some names for another one without an error:
 * it cuts a name after 63 bytes, and reads "$user" in a search_path as the
 * schema named after the account. Such a name is refused here, before
 * anything is sent.
 *
 * Preconditions: the server is a standard build, where SHOW
 * max_identifier_length says 63. One that is built with another limit is
 * not covered: a lower one still cuts names, and a higher one gets no
 * longer name. Nor is a database whose encoding needs more bytes for a
 * character than UTF-8, such as EUC_JP. "pg_temp" is not refused: it holds
 * only the temporary tables of the session.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     PostgreSqlName::searchPath('tenant_42');   // '"tenant_42", public'
 *
 * References: ADR-019; SPEC-001 §3.3.
 *
 * @see https://www.postgresql.org/docs/current/sql-syntax-lexical.html#SQL-SYNTAX-IDENTIFIERS
 * @since 5.2.0
 *
 * @internal
 */
final class PostgreSqlName
{
    /** NAMEDATALEN - 1; bytes, not characters. */
    private const int MAX_BYTES = 63;

    private function __construct() {}

    /**
     * The name, when it is not too long for the server.
     *
     * The server converts the name before it counts. In a session with another charset than UTF-8 a byte that is not
     * ASCII may need three there, so it counts as three.
     *
     * @throws ConfigurationException 6013
     */
    public static function whole(string $name, string $charset = 'UTF8'): string
    {
        $isUtf8 = preg_match('/\Au(tf|nicode)/i', $charset) === 1;
        $bytes = strlen($name) + ($isUtf8 ? 0 : 2 * (int) preg_match_all('/[\x80-\xff]/', $name));

        return $bytes <= self::MAX_BYTES ? $name : throw ConfigurationException::databaseNotFound(new \LengthException('PostgreSQL uses the first 63 bytes of a name only.'));
    }

    /**
     * The value of search_path that leads to the schema, and then to "public".
     *
     * @throws ConfigurationException 6013
     */
    public static function searchPath(string $schema, string $charset = 'UTF8'): string
    {
        if ($schema === '$user') {
            throw ConfigurationException::databaseNotFound(new \DomainException('PostgreSQL reads "$user" as the schema named after the account.'));
        }

        return '"' . str_replace('"', '""', self::whole($schema, $charset)) . '", public';
    }
}
