<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Schema;

/**
 * The parts of a CREATE INDEX statement of SQLite, and its condition. SQLite
 * keeps the statement as somebody wrote it, and no pragma tells an expression
 * or a condition.
 *
 * Preconditions: a statement that SQLite took; its parentheses and quotes
 * match. An index of a constraint has no statement, and '' gives no part.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Schema\SqliteIndexStatement;
 *
 * $index = SqliteIndexStatement::of('CREATE INDEX i ON users (lower(email), id DESC) WHERE deleted_at IS NULL');
 *
 * assert($index->parts === ['lower(email)', 'id']);
 * assert($index->condition === 'deleted_at IS NULL');
 * ```
 *
 * References: ADR-008; SPEC-001 §2.1.
 *
 * @see https://www.sqlite.org/lang_createindex.html
 *
 * @internal
 *
 * @since 6.0.0
 */
final readonly class SqliteIndexStatement
{
    /** A quoted text or name, a comment, a sign that divides the statement, and what is between them. */
    private const string TOKEN = <<<'REGEX'
        ~ '(?:[^']++|'')*+' | "(?:[^"]++|"")*+" | `(?:[^`]++|``)*+` | \[[^\]]*+\] | --[^\n]*+ | /\*.*?\*/ | [(),] | [^'"`\[(),/-]++ | . ~xs
        REGEX;

    /** @param list<string> $parts the columns and expressions, without the direction */
    private function __construct(
        public array $parts,
        public ?string $condition,
    ) {}

    public static function of(string $sql): self
    {
        preg_match_all(self::TOKEN, $sql, $tokens);
        $texts = [''];
        $depth = 0;

        foreach ($tokens[0] as $token) {
            $depth += match ($token) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };

            // The list of the parts is the first group, so what divides them is at depth 1.
            if ($depth === 1 && ($token === ',' || $token === '(') || $depth === 0 && $token === ')') {
                $texts[] = '';

                continue;
            }

            $texts[array_key_last($texts)] .= $token;
        }

        return new self(
            parts: array_map(self::withoutDirection(...), array_slice($texts, offset: 1, length: -1)),
            condition: preg_match('~\A(?:\s|--[^\n]*+\n|/\*.*?\*/)*+WHERE\b\s*+(?<condition>.+?)\s*+\z~is', end($texts), $match) === 1 ? $match['condition'] : null,
        );
    }

    private static function withoutDirection(string $part): string
    {
        return trim((string) preg_replace('~\s+(?:ASC|DESC)\s*+\z~i', replacement: '', subject: $part));
    }
}
