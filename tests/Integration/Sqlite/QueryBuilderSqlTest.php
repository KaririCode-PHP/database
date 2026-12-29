<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Core\Connection\DefaultConnection;
use KaririCode\Database\Enum\ParameterType;
use KaririCode\Database\Enum\UnionType;
use KaririCode\Database\Exception\QueryException;
use KaririCode\Database\Core\Middleware\LoggingMiddleware;
use KaririCode\Database\Core\Query\SqlQueryBuilder;
use KaririCode\Database\Tests\Support\RecordingLogger;
use KaririCode\Database\Tests\Support\Sqlite;
use KaririCode\Database\Core\Type\ScalarValue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pins the exact SQL the builder writes for each clause, the parameters it
 * keeps, and how a bulk insert splits rows by the platform's placeholder
 * limit.
 */
#[CoversClass(SqlQueryBuilder::class)]
final class QueryBuilderSqlTest extends TestCase
{
    private DefaultConnection $connection;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
        $this->connection = Sqlite::connection([new LoggingMiddleware($this->logger)]);
    }

    #[Test]
    public function selectWithoutColumnsSelectsEverything(): void
    {
        self::assertSame('SELECT * FROM t', $this->builder()->select()->from('t')->sql());
    }

    #[Test]
    public function aliasesConnectorsAndPagination(): void
    {
        $sql = $this->builder()
            ->select('x.id')
            ->from('t', 'x')
            ->where('x.a = 1')
            ->andWhere('x.b = 2')
            ->orWhere('x.c = 3')
            ->setMaxResults(2)
            ->setFirstResult(3)
            ->sql();

        self::assertSame('SELECT x.id FROM t x WHERE x.a = 1 AND x.b = 2 OR x.c = 3 LIMIT 2 OFFSET 3', $sql);
    }

    /** SQL reads AND before OR, whatever the order of the calls. */
    #[Test]
    public function thePredicatesKeepTheOrderOfTheCalls(): void
    {
        self::assertSame('SELECT * FROM t WHERE a = 1 OR b = 1 AND c = 1', $this->builder()->select()->from('t')->where('a = 1')->orWhere('b = 1')->andWhere('c = 1')->sql());
        self::assertSame('SELECT * FROM t WHERE (a = 1 OR b = 1) AND c = 1', $this->builder()->select()->from('t')->where('a = 1 OR b = 1')->andWhere('c = 1')->sql());
    }

    /** One predicate has nothing beside it, so it keeps its text. */
    #[Test]
    public function aPredicateAloneKeepsItsText(): void
    {
        self::assertSame('SELECT * FROM t WHERE a = 1 OR b = 1', $this->builder()->select()->from('t')->where('a = 1 OR b = 1')->sql());
        self::assertSame('SELECT a FROM t GROUP BY a HAVING a = 1 OR a = 2', $this->builder()->select('a')->from('t')->groupBy('a')->having('a = 1 OR a = 2')->sql());
        self::assertSame('DELETE FROM t WHERE a = 1 OR b = 1', $this->builder()->delete('t')->andWhere('a = 1 OR b = 1')->sql());
    }

    #[Test]
    public function unionKeepsItsFirstQueryAndNamesEachKind(): void
    {
        self::assertSame('SELECT 1', $this->builder()->union('SELECT 1')->sql());

        $sql = $this->builder()
            ->union('SELECT 1')
            ->addUnion('SELECT 2', UnionType::All)
            ->addUnion('SELECT 3')
            ->setMaxResults(5)
            ->setFirstResult(1)
            ->sql();

        self::assertSame('SELECT 1 UNION ALL SELECT 2 UNION SELECT 3 LIMIT 5 OFFSET 1', $sql);
    }

    /** @return iterable<string, array{\Closure(SqlQueryBuilder): SqlQueryBuilder, string}> */
    public static function unionsThatAddUnionBegins(): iterable
    {
        yield 'after the SELECT of the builder' => [
            static fn(SqlQueryBuilder $q): SqlQueryBuilder => $q->select('id')->from('t', 'x')->where('x.id < 3')->addUnion('SELECT 9'),
            'SELECT id FROM t x WHERE x.id < 3 UNION SELECT 9',
        ];
        yield 'before select() and from() are called' => [
            static fn(SqlQueryBuilder $q): SqlQueryBuilder => $q->addUnion('SELECT 9', UnionType::All)->select('id')->from('t'),
            'SELECT id FROM t UNION ALL SELECT 9',
        ];
        yield 'after a SELECT without a table' => [
            static fn(SqlQueryBuilder $q): SqlQueryBuilder => $q->select('1 AS n')->addUnion('SELECT 2'),
            'SELECT 1 AS n UNION SELECT 2',
        ];
        yield 'with nothing before it' => [static fn(SqlQueryBuilder $q): SqlQueryBuilder => $q->addUnion('SELECT 1', UnionType::All), 'SELECT 1'];
        yield 'one after the other' => [
            static fn(SqlQueryBuilder $q): SqlQueryBuilder => $q->addUnion('SELECT 1')->addUnion('SELECT 2', UnionType::All)->addUnion('SELECT 3'),
            'SELECT 1 UNION ALL SELECT 2 UNION SELECT 3',
        ];
        yield 'sorted and cut after the last query' => [
            static fn(SqlQueryBuilder $q): SqlQueryBuilder => $q->select('id')->from('t')->orderBy('id')->setMaxResults(2)->addUnion('SELECT 9'),
            'SELECT id FROM t UNION SELECT 9 ORDER BY id ASC LIMIT 2',
        ];
        yield 'behind a common table expression' => [
            static fn(SqlQueryBuilder $q): SqlQueryBuilder => $q->with('c', 'SELECT 1 AS n')->select('n')->from('c')->addUnion('SELECT 2'),
            'WITH c AS (SELECT 1 AS n) SELECT n FROM c UNION SELECT 2',
        ];
    }

    /** @param \Closure(SqlQueryBuilder): SqlQueryBuilder $build */
    #[DataProvider('unionsThatAddUnionBegins')]
    #[Test]
    public function addUnionNeedsNoUnionBeforeIt(\Closure $build, string $sql): void
    {
        self::assertSame($sql, $build($this->builder())->sql());
    }

    #[Test]
    public function unionAndSelectEachBeginAQueryOfTheirOwn(): void
    {
        self::assertSame('SELECT 1 UNION SELECT 2', $this->builder()->select('id')->from('t')->union('SELECT 1')->addUnion('SELECT 2')->sql());
        self::assertSame('SELECT id FROM t', $this->builder()->union('SELECT 1')->addUnion('SELECT 2')->select('id')->from('t')->sql());
    }

    /** A union is sorted and cut as a whole, after its last query. */
    #[Test]
    public function aUnionIsSortedAfterItsLastQuery(): void
    {
        $union = $this->builder()->union('SELECT 1 AS n')->addUnion('SELECT 3')->addUnion('SELECT 2')->orderBy('n', 'DESC')->setMaxResults(2);

        self::assertSame('SELECT 1 AS n UNION SELECT 3 UNION SELECT 2 ORDER BY n DESC LIMIT 2', $union->sql());
        self::assertSame([3, 2], $union->executeQuery()->fetchFirstColumn());
    }

    #[Test]
    public function joinsFollowTheTableInTheOrderOfTheCalls(): void
    {
        $sql = $this->builder()
            ->select('u.name', 'o.total', 'c.code', 's.city')
            ->from('users', 'u')
            ->innerJoin(fromAlias: 'u', table: 'orders', alias: 'o', condition: 'o.user_id = u.id')
            ->leftJoin(fromAlias: 'o', table: 'coupons', alias: 'c', condition: 'c.order_id = o.id')
            ->rightJoin(fromAlias: 'o', table: 'shops', alias: 's', condition: 's.id = o.shop_id')
            ->sql();

        self::assertSame(
            'SELECT u.name, o.total, c.code, s.city FROM users u INNER JOIN orders o ON o.user_id = u.id'
                . ' LEFT JOIN coupons c ON c.order_id = o.id RIGHT JOIN shops s ON s.id = o.shop_id',
            $sql,
        );
    }

    #[Test]
    public function groupsAndOrdersAddUpUntilTheyStartAgain(): void
    {
        $query = $this->builder()->select('a')->from('t')->groupBy('a')->addGroupBy('b', 'c')->orderBy('a')->addOrderBy('b', 'DESC')->addOrderBy('c');
        self::assertSame('SELECT a FROM t GROUP BY a, b, c ORDER BY a ASC, b DESC, c ASC', $query->sql());

        $query->groupBy('d')->orderBy('d', 'DESC');
        self::assertSame('SELECT a FROM t GROUP BY d ORDER BY d DESC', $query->sql());
    }

    #[Test]
    public function eachClauseHasItsPlaceWhateverTheOrderOfTheCalls(): void
    {
        $sql = $this->builder()
            ->setFirstResult(4)
            ->setMaxResults(2)
            ->orderBy('city')
            ->having('COUNT(*) > 1')
            ->groupBy('s.city')
            ->where('s.open = 1')
            ->innerJoin(fromAlias: 's', table: 'orders', alias: 'o', condition: 'o.shop_id = s.id')
            ->from('shops', 's')
            ->distinct()
            ->select('s.city')
            ->with('shops', 'SELECT 1 AS id')
            ->sql();

        self::assertSame(
            'WITH shops AS (SELECT 1 AS id) SELECT DISTINCT s.city FROM shops s INNER JOIN orders o ON o.shop_id = s.id'
                . ' WHERE s.open = 1 GROUP BY s.city HAVING COUNT(*) > 1 ORDER BY city ASC LIMIT 2 OFFSET 4',
            $sql,
        );
    }

    #[Test]
    public function commonTableExpressions(): void
    {
        self::assertSame(
            'WITH c AS (SELECT 1 AS n) SELECT n FROM c',
            $this->builder()->with('c', 'SELECT 1 AS n')->select('n')->from('c')->sql(),
        );
        self::assertSame(
            'WITH RECURSIVE a AS (SELECT 1), b AS (SELECT 2) SELECT * FROM b',
            $this->builder()->with('a', 'SELECT 1', true)->with('b', 'SELECT 2')->select()->from('b')->sql(),
        );
    }

    #[Test]
    public function insertUpdateAndDeleteSql(): void
    {
        self::assertSame('INSERT INTO t (id, name) VALUES (?, ?)', $this->builder()->insert('t')->values(['id' => 1, 'name' => 'a'])->sql());
        self::assertSame('UPDATE t SET name = :n WHERE id = 1', $this->builder()->update('t')->set('name', ':n')->where('id = 1')->sql());
        self::assertSame('UPDATE t AS u SET name = :n WHERE u.id = 1', $this->builder()->update('t', 'u')->set('name', ':n')->where('u.id = 1')->sql());
        self::assertSame('DELETE FROM t WHERE id = 1', $this->builder()->delete('t')->where('id = 1')->sql());
        self::assertSame('DELETE FROM t AS u WHERE u.id = 1', $this->builder()->delete('t', 'u')->where('u.id = 1')->sql());
    }

    #[Test]
    public function insertBindsItsValues(): void
    {
        $this->connection->executeStatement('CREATE TABLE t (id INTEGER, name TEXT)');

        $affected = $this->builder()->insert('t')->values(['id' => 9, 'name' => 'z'])->executeStatement();

        self::assertSame(1, $affected);
        self::assertSame([['id' => 9, 'name' => 'z']], $this->connection->executeQuery('SELECT id, name FROM t')->fetchAllAssociative());
    }

    #[Test]
    public function parametersKeepTheirTypesOnlyWhenGiven(): void
    {
        $builder = $this->builder();
        $first = $builder->createNamedParameter('a');
        $second = $builder->createNamedParameter('b', ParameterType::INTEGER->value);

        self::assertSame([':dcValue1', ':dcValue2'], [$first, $second]);
        self::assertSame([':dcValue1' => 'a', ':dcValue2' => 'b'], $builder->parameters());
        self::assertSame([':dcValue2' => ParameterType::INTEGER->value], $builder->parameterTypes());
    }

    #[Test]
    public function bulkInsertWritesEveryColumnOfEveryRow(): void
    {
        $this->connection->executeStatement('CREATE TABLE p (id INTEGER, name TEXT)');

        self::assertSame(1, $this->builder()->insert('p')->bulkValues([['id' => 1, 'name' => 'one']])->executeStatement());
        self::assertSame(2, $this->builder()->insert('p')->bulkValues([['id' => 2, 'name' => 'two'], ['id' => 3]])->executeStatement());

        self::assertSame(
            [['id' => 1, 'name' => 'one'], ['id' => 2, 'name' => 'two'], ['id' => 3, 'name' => null]],
            $this->connection->executeQuery('SELECT id, name FROM p ORDER BY id')->fetchAllAssociative(),
        );
    }

    /** The keys of every row are its columns, and the platform quotes them. */
    #[Test]
    public function theSqlOfABulkInsertHasOnePlaceholderForEachColumnOfEachRow(): void
    {
        $rows = [['id' => 1, 'name' => 'one'], ['id' => 2, 'note' => 'late'], ['id' => 3]];

        self::assertSame(
            'INSERT INTO "p" ("id", "name", "note") VALUES (?, ?, ?), (?, ?, ?), (?, ?, ?)',
            $this->builder()->insert('p')->bulkValues($rows)->sql(),
        );
    }

    #[Test]
    public function bulkInsertSplitsByThePlaceholderLimit(): void
    {
        $limit = $this->connection->platform->maxPlaceholders();
        $this->connection->executeStatement('CREATE TABLE three (a INTEGER, b INTEGER, c INTEGER)');
        $this->connection->executeStatement('CREATE TABLE four (a INTEGER, b INTEGER, c INTEGER, d INTEGER)');
        $this->connection->executeStatement('CREATE TABLE one (a INTEGER)');

        $perChunk = intdiv($limit, 3);
        $rows = $perChunk + 5;
        $affected = $this->builder()->insert('three')->bulkValues(self::rows($rows, ['a', 'b', 'c']))->executeStatement();
        self::assertSame($rows, $affected, 'the count adds every chunk');
        self::assertSame(2, $this->insertStatements('three'));
        self::assertSame($rows, $this->rowCount('three'));

        // 4 columns do not divide the limit evenly: rounding up would overflow it.
        $fourRows = intdiv($limit, 4) + 1;
        $this->builder()->insert('four')->bulkValues(self::rows($fourRows, ['a', 'b', 'c', 'd']))->executeStatement();
        self::assertSame(2, $this->insertStatements('four'));

        // One column: a whole chunk holds as many rows as the limit allows.
        $this->builder()->insert('one')->bulkValues(self::rows($limit, ['a']))->executeStatement();
        self::assertSame(1, $this->insertStatements('one'));
        self::assertSame($limit, $this->rowCount('one'));
    }

    #[Test]
    public function AQueryWithoutAKindIsAnInvalidState(): void
    {
        $builder = $this->builder()->union('SELECT 1');
        (new \ReflectionProperty(SqlQueryBuilder::class, 'type'))->setValue($builder, 'MERGE');

        $this->expectException(QueryException::class);
        $this->expectExceptionCode(6040);
        $builder->sql();
    }

    private function builder(): SqlQueryBuilder
    {
        $builder = $this->connection->createQueryBuilder();
        self::assertInstanceOf(SqlQueryBuilder::class, $builder);

        return $builder;
    }

    /**
     * @param list<string> $columns
     * @return list<array<string, int>>
     */
    private static function rows(int $count, array $columns): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = array_fill_keys($columns, $i);
        }

        return $rows;
    }

    private function insertStatements(string $table): int
    {
        $count = 0;
        foreach ($this->logger->records as [, $message, $context]) {
            $sql = $message === 'Statement executed.' ? ($context['sql'] ?? null) : null;
            if (is_string($sql) && str_starts_with($sql, "INSERT INTO \"{$table}\"")) {
                $count++;
            }
        }

        return $count;
    }

    private function rowCount(string $table): int
    {
        return ScalarValue::asInt($this->connection->executeQuery("SELECT COUNT(*) FROM {$table}")->fetchOne(), 'integer');
    }
}
