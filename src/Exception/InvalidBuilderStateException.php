<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * The query builder was asked for something that gives no statement.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6040. It implements QueryException, so a catch of
 * that name takes it.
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
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Exception\InvalidBuilderStateException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * try {
 *     $connection->createQueryBuilder()->select('*')->from('orders')->setMaxResults(-1);
 * } catch (InvalidBuilderStateException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->getCode() === 6040);
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-009; SPEC-001 §12 (code 6040).
 *
 * @see https://www.sqlite.org/lang_select.html#limitoffset
 * @since 6.0.0
 *
 * @api
 */
final class InvalidBuilderStateException extends \RuntimeException implements QueryException, Configuration
{
    use CarriesSqlState;

    private function __construct(string $rule)
    {
        parent::__construct(message: '[DB_6040] ' . $rule, code: 6040);
        $this->sqlState = null;
    }

    public static function withoutStatement(): self
    {
        return new self('The query builder has no statement yet: begin with select(), insert(), update(), delete() or union().');
    }

    public static function negativeRowCount(): self
    {
        return new self('The limit and the offset of a query are not negative.');
    }

    public static function innerSqlNotRead(): self
    {
        return new self('The placeholders in the SQL of an inner query could not be read.');
    }
}
