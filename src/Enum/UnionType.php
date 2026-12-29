<?php

declare(strict_types=1);

namespace KaririCode\Database\Enum;

/**
 * Whether QueryBuilder::addUnion() keeps duplicate rows (UNION ALL) or
 * removes them (UNION).
 *
 * Preconditions: none.
 *
 * Thread-safety: an enum; immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Enum\UnionType;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * $emails = static fn(UnionType $type): array => $connection->createQueryBuilder()
 *     ->union("SELECT 'ana@example.com'")
 *     ->addUnion("SELECT 'ana@example.com'", $type)
 *     ->executeQuery()
 *     ->fetchFirstColumn();
 *
 * assert(count($emails(UnionType::All)) === 2);
 * assert(count($emails(UnionType::Distinct)) === 1);
 * ```
 *
 * References: ADR-009; SPEC-001 §5.
 *
 * @see https://www.postgresql.org/docs/current/queries-union.html
 *
 * @api
 */
enum UnionType
{
    case Distinct;
    case All;
}
