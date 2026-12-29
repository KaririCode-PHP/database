<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Query;

/**
 * A group of predicates joined by AND or OR, which may nest; a group of
 * two or more renders in parentheses, and so does a part of it that has an
 * OR, XOR or || of its own, so nesting keeps its precedence.
 *
 * Preconditions: parts are SQL predicates written in code.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Query\CompositeExpression;
 *
 * $visible = CompositeExpression::and(
 *     'deleted_at IS NULL',
 *     CompositeExpression::or('owner_id = :user', 'is_public = 1'),
 * );
 *
 * assert((string) $visible === '(deleted_at IS NULL AND (owner_id = :user OR is_public = 1))');
 * ```
 *
 * References: ADR-009; SPEC-001 §5.
 *
 * @see https://www.postgresql.org/docs/current/sql-syntax-lexical.html#SQL-PRECEDENCE
 *
 * @api
 */
final class CompositeExpression implements \Stringable
{
    /** @param array<int, string|self> $parts */
    private function __construct(
        private readonly string $type,
        private readonly array $parts,
    ) {}

    public static function and(string|self ...$parts): self
    {
        return new self('AND', array_values($parts));
    }

    public static function or(string|self ...$parts): self
    {
        return new self('OR', array_values($parts));
    }

    #[\Override]
    public function __toString(): string
    {
        if (count($this->parts) === 1) {
            return (string) $this->parts[0];
        }

        $joined = implode(" {$this->type} ", array_map(static fn(string|self $part): string => WholePredicate::of((string) $part), $this->parts));

        return "({$joined})";
    }
}
