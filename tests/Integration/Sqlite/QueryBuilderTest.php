<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Contract\QueryBuilder;
use KaririCode\Database\Core\Query\ExpressionBuilder;
use KaririCode\Database\Enum\UnionType;
use KaririCode\Database\Exception\QueryException;
use KaririCode\Database\Tests\Support\HostileValues;
use KaririCode\Database\Tests\Support\ScopedRows;
use KaririCode\Database\Tests\Support\Sqlite;
use KaririCode\Database\Core\Type\ScalarValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class QueryBuilderTest extends TestCase
{
    use HostileValues;
    use ScopedRows;

    private \KaririCode\Database\Core\Connection\DefaultConnection $c;

    protected function setUp(): void
    {
        $this->c = Sqlite::connection();
        $this->c->executeStatement('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT)');
        foreach ([[1, 'a'], [2, 'b'], [3, 'c']] as [$id, $name]) {
            $this->c->insert('t', ['id' => $id, 'name' => $name]);
        }
    }

    #[Test]
    public function distinctDropsDuplicateRows(): void
    {
        $this->c->insert('t', ['id' => 4, 'name' => 'a']);
        self::assertCount(3, $this->c->createQueryBuilder()->select('name')->distinct()->from('t')->executeQuery()->fetchAllAssociative());
    }

    #[Test]
    public function unionAllThenUnion(): void
    {
        $r = $this->c->createQueryBuilder()->union('SELECT 1 AS x')->addUnion('SELECT 1', UnionType::All)->addUnion('SELECT 2')->executeQuery()->fetchFirstColumn();
        sort($r);
        self::assertSame([1, 2], array_map(static fn(mixed $v): int => ScalarValue::asInt($v, 'integer'), $r));
    }

    #[Test]
    public function addUnionGivesItsRowsWithThoseOfTheSelect(): void
    {
        $query = $this->c->createQueryBuilder();
        $query->select('id')->from('t')->where('id > ' . $query->createNamedParameter(1))->addUnion('SELECT 7')->addUnion('SELECT 3')->orderBy('id', 'DESC');

        self::assertSame([7, 3, 2], $query->executeQuery()->fetchFirstColumn());
    }

    #[Test]
    public function recursiveCte(): void
    {
        $qb = $this->c->createQueryBuilder()->with('nums', 'SELECT 1 AS n UNION ALL SELECT n + 1 FROM nums WHERE n < 5', true)->select('n')->from('nums');
        self::assertSame([1, 2, 3, 4, 5], array_map(static fn(mixed $v): int => ScalarValue::asInt($v, 'integer'), $qb->executeQuery()->fetchFirstColumn()));
    }

    /** @return iterable<string, array{\Closure(QueryBuilder, QueryBuilder): mixed}> how the outer builder takes the inner one, which finds row 2 */
    public static function waysToTakeAnotherBuilder(): iterable
    {
        yield 'with()' => [static fn(QueryBuilder $outer, QueryBuilder $inner): mixed => $outer->with('found', $inner)->select('name')->from('found')];
        yield 'union()' => [static fn(QueryBuilder $outer, QueryBuilder $inner): mixed => $outer->union($inner)];
        yield 'addUnion()' => [static fn(QueryBuilder $outer, QueryBuilder $inner): mixed => $outer->union("SELECT name FROM t WHERE name = 'b'")->addUnion($inner)];
        yield 'addUnion() alone' => [static fn(QueryBuilder $outer, QueryBuilder $inner): mixed => $outer->addUnion($inner)];
    }

    /** Another builder gives its SQL only, so its parameters are created on the one that runs. */
    #[DataProvider('waysToTakeAnotherBuilder')]
    #[Test]
    public function theParametersOfAnInnerBuilderAreCreatedOnTheOuterOne(\Closure $take): void
    {
        $outer = $this->c->createQueryBuilder();
        $inner = $this->c->createQueryBuilder()->select('name')->from('t');
        $inner->where('id = ' . $outer->createNamedParameter(2))->andWhere('name = ' . $outer->createNamedParameter('b'));

        $take($outer, $inner);

        self::assertSame(['b'], $outer->executeQuery()->fetchFirstColumn());
    }

    #[Test]
    public function namedParameter(): void
    {
        $qb = $this->c->createQueryBuilder();
        $qb->select('name')->from('t')->where('id = ' . $qb->createNamedParameter(2));
        self::assertSame('b', $qb->executeQuery()->fetchOne());
    }

    /** Positional keys are 0-based, as in Doctrine DBAL 4.2 (QueryBuilder, line 1463). */
    #[Test]
    public function positionalParameters(): void
    {
        $qb = $this->c->createQueryBuilder();
        $qb->select('COUNT(*)')->from('t')->where('id >= ' . $qb->createPositionalParameter(2))->andWhere('id <= ' . $qb->createPositionalParameter(3));
        self::assertSame(2, ScalarValue::asInt($qb->executeQuery()->fetchOne(), 'integer'));
    }

    /** @return iterable<string, array{\Closure(ExpressionBuilder, QueryBuilder): string, list<int>}> the condition, with its values bound to the query, and the rows that meet it */
    public static function conditions(): iterable
    {
        yield 'equal' => [static fn(ExpressionBuilder $e, QueryBuilder $q): string => $e->eq('price', $q->createNamedParameter(20)), [2]];
        yield 'not equal' => [static fn(ExpressionBuilder $e, QueryBuilder $q): string => $e->neq('price', $q->createNamedParameter(20)), [1, 3, 4]];
        yield 'less' => [static fn(ExpressionBuilder $e, QueryBuilder $q): string => $e->lt('price', $q->createNamedParameter(20)), [1]];
        yield 'at most' => [static fn(ExpressionBuilder $e, QueryBuilder $q): string => $e->lte('price', $q->createNamedParameter(20)), [1, 2]];
        yield 'greater' => [static fn(ExpressionBuilder $e, QueryBuilder $q): string => $e->gt('price', $q->createNamedParameter(20)), [3, 4]];
        yield 'at least' => [static fn(ExpressionBuilder $e, QueryBuilder $q): string => $e->gte('price', $q->createNamedParameter(20)), [2, 3, 4]];
        yield 'like' => [static fn(ExpressionBuilder $e, QueryBuilder $q): string => $e->like('name', $q->createNamedParameter('an%')), [1, 3]];
        yield 'not like' => [static fn(ExpressionBuilder $e, QueryBuilder $q): string => $e->notLike('name', $q->createNamedParameter('an%')), [2, 4]];
        yield 'one of a list' => [static fn(ExpressionBuilder $e, QueryBuilder $q): string => $e->in('price', $q->createNamedParameter(10) . ', ' . $q->createNamedParameter(40)), [1, 4]];
        yield 'none of a list' => [static fn(ExpressionBuilder $e, QueryBuilder $q): string => $e->notIn('price', $q->createNamedParameter(10) . ', ' . $q->createNamedParameter(40)), [2, 3]];
        yield 'between, with both ends' => [
            static fn(ExpressionBuilder $e, QueryBuilder $q): string => $e->between(column: 'price', min: $q->createNamedParameter(20), max: $q->createNamedParameter(30)),
            [2, 3],
        ];
        yield 'without a value' => [static fn(ExpressionBuilder $e): string => $e->nullCondition('price'), [5]];
        yield 'with a value' => [static fn(ExpressionBuilder $e): string => $e->notNullCondition('price'), [1, 2, 3, 4]];
    }

    /**
     * @param \Closure(ExpressionBuilder, QueryBuilder): string $condition
     * @param list<int> $found
     */
    #[DataProvider('conditions')]
    #[Test]
    public function aConditionFindsTheRowsThatMeetIt(\Closure $condition, array $found): void
    {
        $this->c->executeStatement('CREATE TABLE products (id INTEGER PRIMARY KEY, price INTEGER, name TEXT)');
        $this->c->executeStatement("INSERT INTO products VALUES (1, 10, 'ana'), (2, 20, 'bia'), (3, 30, 'ane'), (4, 40, 'caio'), (5, NULL, NULL)");
        $query = $this->c->createQueryBuilder();

        $query->select('id')->from('products')->where($condition(new ExpressionBuilder(), $query))->orderBy('id');

        self::assertSame($found, $query->executeQuery()->fetchFirstColumn());
    }

    /** @return iterable<string, array{\Closure(QueryBuilder): QueryBuilder, list<array{string, ?int}>}> */
    public static function joins(): iterable
    {
        yield 'an inner join drops the row without a match' => [
            static fn(QueryBuilder $q): QueryBuilder => $q->innerJoin(fromAlias: 't', table: 'orders', alias: 'o', condition: 'o.t_id = t.id'),
            [['a', 30], ['a', 10], ['c', 20]],
        ];
        yield 'a left join keeps it' => [
            static fn(QueryBuilder $q): QueryBuilder => $q->leftJoin(fromAlias: 't', table: 'orders', alias: 'o', condition: 'o.t_id = t.id'),
            [['a', 30], ['a', 10], ['b', null], ['c', 20]],
        ];
    }

    /**
     * @param \Closure(QueryBuilder): QueryBuilder $join
     * @param list<array{string, ?int}> $rows
     */
    #[DataProvider('joins')]
    #[Test]
    public function aJoinAddsTheColumnsOfItsTable(\Closure $join, array $rows): void
    {
        $this->createOrders();
        $query = $join($this->c->createQueryBuilder()->select('t.name', 'o.total')->from('t'))->orderBy('t.name')->addOrderBy('o.total', 'DESC');

        self::assertSame($rows, $query->executeQuery()->fetchAllNumeric());
    }

    #[Test]
    public function rowsAreCountedForEachGroup(): void
    {
        $this->createOrders();
        $query = $this->c->createQueryBuilder()->select('t_id', 'paid', 'COUNT(*)')->from('orders')->groupBy('t_id')->addGroupBy('paid')->orderBy('t_id')->addOrderBy('paid');

        self::assertSame([[1, 0, 1], [1, 1, 1], [3, 1, 1]], $query->executeQuery()->fetchAllNumeric());
    }

    /** The rows of an inner query are compared with those of the table by its alias. */
    #[Test]
    public function anAliasNamesTheTableOfAnUpdateAndOfADelete(): void
    {
        $this->createOrders();
        $paid = 'EXISTS (SELECT 1 FROM orders o WHERE o.t_id = x.id AND o.paid = 1)';

        $updated = $this->c->createQueryBuilder()->update('t', 'x')->set('name', "'paid'")->where($paid)->executeStatement();
        $deleted = $this->c->createQueryBuilder()->delete('t', 'x')->where("NOT {$paid}")->executeStatement();

        self::assertSame([2, 1], [$updated, $deleted]);
        self::assertSame([1 => 'paid', 3 => 'paid'], $this->c->executeQuery('SELECT id, name FROM t ORDER BY id')->fetchAllKeyValue());
    }

    #[Test]
    public function keyValueAndIndexedFetches(): void
    {
        $kv = $this->c->executeQuery('SELECT id, name FROM t ORDER BY id')->fetchAllKeyValue();
        $ix = $this->c->executeQuery('SELECT id, name FROM t ORDER BY id')->fetchAllAssociativeIndexed();
        $it = iterator_to_array($this->c->executeQuery('SELECT id, name FROM t ORDER BY id')->iterateKeyValue());
        self::assertSame([1 => 'a', 2 => 'b', 3 => 'c'], $kv);
        self::assertSame(['name' => 'b'], $ix[2]);
        self::assertSame($kv, $it);
    }

    #[Test]
    public function convenienceDml(): void
    {
        self::assertSame(1, $this->c->update('t', ['name' => 'z'], ['id' => 3]));
        self::assertSame('z', $this->c->executeQuery('SELECT name FROM t WHERE id = 3')->fetchOne());
        self::assertSame(1, $this->c->delete('t', ['id' => 3]));
    }

    #[DataProvider('valuesThatReadAsSql')]
    #[Group('fail-closed')]
    #[Test]
    public function aValueIsDataWhateverItHolds(string $value): void
    {
        self::assertIsData($this->c, $value);
    }

    /** @param \Closure(QueryBuilder): QueryBuilder $query */
    #[DataProvider('queriesOfOneTenant')]
    #[Group('fail-closed')]
    #[Test]
    public function aPredicateWithAnOrStaysInItsScope(\Closure $query): void
    {
        self::assertStaysInItsScope($this->c, $query);
    }

    #[Group('fail-closed')]
    #[Test]
    public function anUpdateAndADeleteStayInTheirScope(): void
    {
        self::createScopedRows($this->c);

        self::assertSame(1, $this->c->createQueryBuilder()->update('kc_scope')->set('b', '9')->where('tenant = 1')->andWhere('a = 1 OR b = 1')->executeStatement());
        self::assertSame(1, $this->c->createQueryBuilder()->delete('kc_scope')->where('a = 1 OR b = 1')->andWhere('tenant = 1')->executeStatement());
        self::assertSame([2, 3, 4], $this->c->executeQuery('SELECT id FROM kc_scope')->fetchFirstColumn());
        self::assertSame([0, 0, 1], $this->c->executeQuery('SELECT b FROM kc_scope')->fetchFirstColumn());
    }

    /** With parentheses around it, SQLite would take it, and rows of the other tenant with it. */
    #[Group('fail-closed')]
    #[Test]
    public function aPredicateThatClosesMoreThanItOpensIsRefused(): void
    {
        self::createScopedRows($this->c);
        $query = $this->c->createQueryBuilder()->select('id')->from('kc_scope')->where('tenant = 1')->andWhere('a = 1) OR (b = 1');

        $this->expectException(QueryException::class);
        $query->executeQuery();
    }

    /** Two orders of row 1 and one of row 3 of the table t; row 2 has none. */
    private function createOrders(): void
    {
        $this->c->executeStatement('CREATE TABLE orders (t_id INTEGER, total INTEGER, paid INTEGER)');
        $this->c->executeStatement('INSERT INTO orders VALUES (1, 10, 1), (1, 30, 0), (3, 20, 1)');
    }
}
