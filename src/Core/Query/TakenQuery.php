<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Query;

use KaririCode\Database\Contract\QueryBuilder;
use KaririCode\Database\Exception\InvalidBuilderStateException;
use KaririCode\Database\Exception\ParameterMismatchException;

/**
 * A query that another builder takes into its own: the SQL, and the values of
 * its parameters under names that no other query of that builder has.
 *
 * Each builder calls its first parameter :dcValue1, and two queries may use
 * one name for different values, so every parameter of an inner builder gets a
 * new name. A placeholder without a value in the inner builder keeps its
 * name, for the outer one to bind.
 *
 * Preconditions: the inner builder writes SQL with "?" or with names, as PDO
 * asks, not with both.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Query\TakenQuery;
 *
 * $taken = TakenQuery::of('SELECT id FROM users', names: 0, backslashEscapes: false);
 *
 * assert($taken->sql === 'SELECT id FROM users');
 * assert($taken->parameters === []);
 * ```
 *
 * References: ADR-009; SPEC-001 §7.
 *
 * @see https://www.php.net/manual/en/pdo.prepare.php
 *
 * @internal
 */
final readonly class TakenQuery
{
    /** What holds no placeholder: a quoted text or name, a comment, a cast of PostgreSQL and its "??" for "?". */
    private const string OUTSIDE = <<<'REGEX'
        "(?:[^"]++|"")*+" | `[^`]*+` | \$(?<tag>\w*+)\$.*?\$\k<tag>\$ | /\*.*?\*/ | --[^\n]*+ | ::++ | \?\?
        REGEX;

    private const string TEXT = "'(?:[^']++|'')*+'";

    /** The text of MySQL and MariaDB, where a backslash keeps the quote after it in the text, and their other comment. */
    private const string ESCAPED_TEXT = "'(?:[^'\\\\]++|''|\\\\.)*+' | \\#[^\n]*+";

    /**
     * @param array<int|string, mixed> $parameters
     * @param array<int|string, int> $types
     */
    private function __construct(
        public string $sql,
        public array $parameters = [],
        public array $types = [],
    ) {}

    /**
     * @param int $names how many names the outer builder has given already
     *
     * @throws ParameterMismatchException when the inner builder has values for some of its "?" only
     */
    public static function of(string|QueryBuilder $query, int $names, bool $backslashEscapes): self
    {
        if (!$query instanceof QueryBuilder) {
            return new self($query);
        }

        $values = $query->parameters();

        if ($values === []) {
            return new self($query->sql());
        }

        $renamed = [];
        foreach (array_keys($values) as $key) {
            $renamed[is_int($key) ? $key : ltrim($key, ':')] = ':dcInner' . ++$names;
        }

        return new self(
            sql: self::renamedIn(sql: $query->sql(), renamed: $renamed, backslashEscapes: $backslashEscapes),
            parameters: array_combine($renamed, $values),
            types: self::typesOf($query->parameterTypes(), $renamed),
        );
    }

    /** @param array<int|string, string> $renamed placeholder without ":", or the number of a "?" => the new name */
    private static function renamedIn(string $sql, array $renamed, bool $backslashEscapes): string
    {
        $position = 0;
        $pattern = '~' . ($backslashEscapes ? self::ESCAPED_TEXT : self::TEXT) . ' | ' . self::OUTSIDE . ' | (?<place>\?|:\w++)~xs';

        return preg_replace_callback($pattern, static function (array $match) use ($renamed, &$position): string {
            $place = $match['place'] ?? '';

            if ($place !== '?') {
                return $renamed[substr($place, 1)] ?? $match[0];
            }

            return $renamed[$position++] ?? throw ParameterMismatchException::withPlaceholders();
        }, $sql) ?? throw InvalidBuilderStateException::innerSqlNotRead();
    }

    /**
     * @param array<int|string, int> $types
     * @param array<int|string, string> $renamed
     *
     * @return array<string, int>
     */
    private static function typesOf(array $types, array $renamed): array
    {
        $taken = [];
        foreach ($types as $key => $type) {
            $name = $renamed[is_int($key) ? $key : ltrim($key, ':')] ?? null;
            if ($name !== null) {
                $taken[$name] = $type;
            }
        }

        return $taken;
    }
}
