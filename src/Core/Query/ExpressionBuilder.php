<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Query;

/**
 * Writes predicate SQL for QueryBuilder clauses (eq, lt, like, in,
 * between, IS NULL) and groups them with AND and OR.
 *
 * Preconditions: columns and values are SQL fragments, normally a column
 * name and a placeholder from createNamedParameter(); nothing is escaped
 * or bound here.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Core\Query\ExpressionBuilder;
 * use KaririCode\Database\Enum\ParameterType;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())
 *     ->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
 * $qb = $connection->createQueryBuilder();
 * $expr = new ExpressionBuilder();
 *
 * $qb->select('id')->from('users')->where((string) $expr->and(
 *     $expr->eq('status', $qb->createNamedParameter('active')),
 *     $expr->gte('age', $qb->createNamedParameter(18, ParameterType::INTEGER->value)),
 * ));
 *
 * assert($qb->sql() === 'SELECT id FROM users WHERE (status = :dcValue1 AND age >= :dcValue2)');
 * ```
 *
 * References: ADR-009; SPEC-001 §5.
 *
 * @see https://www.php.net/manual/en/pdo.prepared-statements.php
 *
 * @api
 */
final class ExpressionBuilder
{
    public function and(string ...$parts): CompositeExpression
    {
        return CompositeExpression::and(...$parts);
    }

    public function or(string ...$parts): CompositeExpression
    {
        return CompositeExpression::or(...$parts);
    }

    public function eq(string $column, string $value): string
    {
        return "{$column} = {$value}";
    }

    public function neq(string $column, string $value): string
    {
        return "{$column} <> {$value}";
    }

    public function lt(string $column, string $value): string
    {
        return "{$column} < {$value}";
    }

    public function lte(string $column, string $value): string
    {
        return "{$column} <= {$value}";
    }

    public function gt(string $column, string $value): string
    {
        return "{$column} > {$value}";
    }

    public function gte(string $column, string $value): string
    {
        return "{$column} >= {$value}";
    }

    /** The condition that the column is NULL. */
    public function nullCondition(string $column): string
    {
        return "{$column} IS NULL";
    }

    /** The condition that the column is not NULL. */
    public function notNullCondition(string $column): string
    {
        return "{$column} IS NOT NULL";
    }

    /**
     * @deprecated 5.1.0 Removed in 6.0.0: use nullCondition(), since a name that asks a question returns a bool (Specification 4.8.1 §18, E-089; ADR-017).
     */
    public function isNull(string $column): string
    {
        return $this->nullCondition($column);
    }

    /**
     * @deprecated 5.1.0 Removed in 6.0.0: use notNullCondition(), since a name that asks a question returns a bool (Specification 4.8.1 §18, E-089; ADR-017).
     */
    public function isNotNull(string $column): string
    {
        return $this->notNullCondition($column);
    }

    public function like(string $column, string $value): string
    {
        return "{$column} LIKE {$value}";
    }

    public function notLike(string $column, string $value): string
    {
        return "{$column} NOT LIKE {$value}";
    }

    public function in(string $column, string $value): string
    {
        return "{$column} IN ({$value})";
    }

    public function notIn(string $column, string $value): string
    {
        return "{$column} NOT IN ({$value})";
    }

    public function between(string $column, string $min, string $max): string
    {
        return "{$column} BETWEEN {$min} AND {$max}";
    }
}
