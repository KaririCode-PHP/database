<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Query;

/**
 * A predicate as it can stand beside others. SQL reads AND before OR, XOR
 * and the || of MySQL, so one of those would let a part of the predicate
 * leave the conditions around it: such a predicate gets parentheses. Any
 * other keeps its text.
 *
 * Preconditions: SQL written in code. A text that closes more parentheses
 * than it opens is no predicate: it stays as it is, and the server refuses
 * it.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     WholePredicate::of('a = 1 OR b = 1');   // '(a = 1 OR b = 1)'
 *     WholePredicate::of("note = 'a OR b'");  // "note = 'a OR b'"
 *
 * References: ADR-009 (query builder); SPEC-001 §5.
 *
 * @see https://dev.mysql.com/doc/refman/8.4/en/operator-precedence.html
 * @since 5.2.0
 *
 * @internal
 */
final class WholePredicate
{
    /**
     * A name, numbers and signs, a quoted text or a group. The servers do not agree on where a text with a backslash
     * ends, nor on what "$", "[", "#", "--" and "/*" start outside quotes, so a predicate with one of them cannot be
     * read here.
     */
    private const string PART = <<<'REGEX'
        (?:
            [a-z_\x80-\xff][\w\x80-\xff]*+
            | [^a-z_\x80-\xff()'"`$\[\#/|-]++
            | \| | /(?!\*) | -(?!-)
            | (?<quoted> '[^'\\]*+' | "[^"\\]*+" | `[^`]*+` )
            | (?<group> \( (?: [^()'"`$\[\#/-]++ | /(?!\*) | -(?!-) | (?&quoted) | (?&group) )*+ \) )
        )
        REGEX;

    private const string WHOLE = '~\A(?:(?!x?or\b|\|\|)' . self::PART . ')*+\z~xi';

    private const string CLOSES_TOO_MUCH = '~\A' . self::PART . '*+\)~xi';

    private function __construct() {}

    /** Whether the text holds one of the operators at all, in a name or a quoted text too: a cheap answer for most queries. */
    public static function mayComeApart(string $sql): bool
    {
        return stripos($sql, 'or') !== false || str_contains($sql, '||');
    }

    public static function of(string $predicate): string
    {
        if (!self::mayComeApart($predicate)) {
            return $predicate;
        }

        // An error of PCRE is no match: a predicate that needs no parentheses means the same with them.
        if (preg_match(self::WHOLE, $predicate) === 1 || preg_match(self::CLOSES_TOO_MUCH, $predicate) === 1) {
            return $predicate;
        }

        // On the line of a comment the parenthesis would be part of it.
        $end = str_contains($predicate, '--') || str_contains($predicate, '#') ? "\n)" : ')';

        return '(' . $predicate . $end;
    }
}
