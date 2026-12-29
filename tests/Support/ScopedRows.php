<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Support;

use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Contract\QueryBuilder;
use PHPUnit\Framework\Assert;

/**
 * Rows of two tenants, and queries that ask for the rows of one of them. A
 * predicate with an OR of its own must not give those of the other.
 */
trait ScopedRows
{
    /** @return iterable<string, array{\Closure(QueryBuilder): QueryBuilder}> each asks for the rows of tenant 1 where a or b is 1 */
    public static function queriesOfOneTenant(): iterable
    {
        yield 'andWhere()' => [static fn(QueryBuilder $q): QueryBuilder => $q->where('tenant = 1')->andWhere('a = 1 OR b = 1')];
        yield 'where() before andWhere()' => [static fn(QueryBuilder $q): QueryBuilder => $q->where('a = 1 OR b = 1')->andWhere('tenant = 1')];
        yield 'both with an OR' => [static fn(QueryBuilder $q): QueryBuilder => $q->where('a = 1 or b = 1')->andWhere('tenant = 1 or tenant = 3')];
        yield 'andHaving()' => [static fn(QueryBuilder $q): QueryBuilder => $q->groupBy('id', 'tenant', 'a', 'b')->having('tenant = 1')->andHaving('a = 1 OR b = 1')];
        yield 'having() before andHaving()' => [static fn(QueryBuilder $q): QueryBuilder => $q->groupBy('id', 'tenant', 'a', 'b')->having('a = 1 OR b = 1')->andHaving('tenant = 1')];
    }

    /** @param \Closure(QueryBuilder): QueryBuilder $query */
    protected static function assertStaysInItsScope(Connection $connection, \Closure $query): void
    {
        self::createScopedRows($connection);

        $found = $query($connection->createQueryBuilder()->select('id')->from('kc_scope'))->executeQuery()->fetchFirstColumn();
        $connection->executeStatement('DROP TABLE kc_scope');

        Assert::assertSame([1], $found);
    }

    private static function createScopedRows(Connection $connection): void
    {
        $connection->executeStatement('DROP TABLE IF EXISTS kc_scope');
        $connection->executeStatement('CREATE TABLE kc_scope (id INTEGER, tenant INTEGER, a INTEGER, b INTEGER)');
        $connection->executeStatement('INSERT INTO kc_scope VALUES (1, 1, 1, 0), (2, 1, 0, 0), (3, 2, 1, 0), (4, 2, 0, 1)');
    }
}
