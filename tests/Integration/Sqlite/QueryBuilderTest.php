<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Contract\QueryBuilder;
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
}
