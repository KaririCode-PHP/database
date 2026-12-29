<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Contract\Result;
use KaririCode\Database\Core\Cache\CachedResult;
use KaririCode\Database\Core\Cache\CacheProfile;
use KaririCode\Database\Core\Driver\Pdo\PdoResult;
use KaririCode\Database\Tests\Support\ArrayCache;
use KaririCode\Database\Tests\Support\Sqlite;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ADR-010: code that reads rows need not know whether they come from the
 * store. Each way to read gives what the result of the driver gives.
 */
#[CoversClass(CachedResult::class)]
#[CoversClass(PdoResult::class)]
final class CachedResultTest extends TestCase
{
    private const string PEOPLE = "SELECT 1 AS id, 'Ana' AS name, 30 AS age UNION ALL SELECT 2, 'Bruno', 41";

    /** @return iterable<string, array{\Closure(Result): mixed, mixed, mixed}> the way, what two rows give, and what no row gives */
    public static function waysToRead(): iterable
    {
        yield 'fetchAssociative()' => [static fn(Result $r): mixed => $r->fetchAssociative(), ['id' => 1, 'name' => 'Ana', 'age' => 30], false];
        yield 'fetchNumeric()' => [static fn(Result $r): mixed => $r->fetchNumeric(), [1, 'Ana', 30], false];
        yield 'fetchOne()' => [static fn(Result $r): mixed => $r->fetchOne(), 1, false];
        yield 'fetchAllAssociative()' => [
            static fn(Result $r): mixed => $r->fetchAllAssociative(),
            [['id' => 1, 'name' => 'Ana', 'age' => 30], ['id' => 2, 'name' => 'Bruno', 'age' => 41]],
            [],
        ];
        yield 'fetchAllNumeric()' => [static fn(Result $r): mixed => $r->fetchAllNumeric(), [[1, 'Ana', 30], [2, 'Bruno', 41]], []];
        yield 'fetchFirstColumn()' => [static fn(Result $r): mixed => $r->fetchFirstColumn(), [1, 2], []];
        yield 'fetchAllKeyValue()' => [static fn(Result $r): mixed => $r->fetchAllKeyValue(), [1 => 'Ana', 2 => 'Bruno'], []];
        yield 'fetchAllAssociativeIndexed()' => [
            static fn(Result $r): mixed => $r->fetchAllAssociativeIndexed(),
            [1 => ['name' => 'Ana', 'age' => 30], 2 => ['name' => 'Bruno', 'age' => 41]],
            [],
        ];
        yield 'iterateAssociative()' => [
            static fn(Result $r): mixed => iterator_to_array($r->iterateAssociative()),
            [['id' => 1, 'name' => 'Ana', 'age' => 30], ['id' => 2, 'name' => 'Bruno', 'age' => 41]],
            [],
        ];
        yield 'iterateNumeric()' => [static fn(Result $r): mixed => iterator_to_array($r->iterateNumeric()), [[1, 'Ana', 30], [2, 'Bruno', 41]], []];
        yield 'iterateColumn(), the first one' => [static fn(Result $r): mixed => iterator_to_array($r->iterateColumn()), [1, 2], []];
        yield 'iterateColumn(), another one' => [static fn(Result $r): mixed => iterator_to_array($r->iterateColumn(1)), ['Ana', 'Bruno'], []];
        yield 'iterateKeyValue()' => [static fn(Result $r): mixed => iterator_to_array($r->iterateKeyValue()), [1 => 'Ana', 2 => 'Bruno'], []];
        yield 'iterateAssociativeIndexed()' => [
            static fn(Result $r): mixed => iterator_to_array($r->iterateAssociativeIndexed()),
            [1 => ['name' => 'Ana', 'age' => 30], 2 => ['name' => 'Bruno', 'age' => 41]],
            [],
        ];
    }

    /** @param \Closure(Result): mixed $read */
    #[DataProvider('waysToRead')]
    #[Test]
    public function theRowsOfTheStoreReadLikeThoseOfTheDriver(\Closure $read, mixed $twoRows, mixed $noRow): void
    {
        self::assertReads($twoRows, self::PEOPLE, $read);
        self::assertReads($noRow, self::PEOPLE . ' LIMIT 0', $read);
    }

    /** @return iterable<string, array{\Closure(Result): mixed, mixed}> */
    public static function readsOfOneColumn(): iterable
    {
        yield 'the value of a pair' => [static fn(Result $r): mixed => $r->fetchAllKeyValue(), [7 => null, 8 => null]];
        yield 'the value of a pair, one at a time' => [static fn(Result $r): mixed => iterator_to_array($r->iterateKeyValue()), [7 => null, 8 => null]];
        yield 'the row behind a key' => [static fn(Result $r): mixed => $r->fetchAllAssociativeIndexed(), [7 => [], 8 => []]];
        yield 'the row behind a key, one at a time' => [static fn(Result $r): mixed => iterator_to_array($r->iterateAssociativeIndexed()), [7 => [], 8 => []]];
        yield 'a column after the last' => [static fn(Result $r): mixed => iterator_to_array($r->iterateColumn(1)), [null, null]];
    }

    /** @param \Closure(Result): mixed $read */
    #[DataProvider('readsOfOneColumn')]
    #[Test]
    public function whatFollowsTheOnlyColumnIsEmpty(\Closure $read, mixed $expected): void
    {
        self::assertReads($expected, 'SELECT 7 AS id UNION ALL SELECT 8', $read);
    }

    /** false is the end of the rows, so a NULL has to stay null. */
    #[Test]
    public function aNullIsNotTheEnd(): void
    {
        self::assertReads([null, false], 'SELECT NULL AS deleted_at', static fn(Result $r): array => [$r->fetchOne(), $r->fetchOne()]);
        self::assertReads([[null], false], 'SELECT NULL AS deleted_at', static fn(Result $r): array => [$r->fetchNumeric(), $r->fetchNumeric()]);
    }

    #[Test]
    public function eachFetchTakesTheNextRow(): void
    {
        self::assertReads(
            [['id' => 1], [2], 3, [['id' => 4]], [], false, false, false],
            'SELECT 1 AS id UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4',
            static fn(Result $r): array => [
                $r->fetchAssociative(), $r->fetchNumeric(), $r->fetchOne(), $r->fetchAllAssociative(),
                $r->fetchAllAssociative(), $r->fetchAssociative(), $r->fetchNumeric(), $r->fetchOne(),
            ],
        );
    }

    /** Only the rows are stored, so without one the number of columns is unknown. */
    #[Test]
    public function theCountsAreThoseOfTheRowsHeld(): void
    {
        $people = new CachedResult([['id' => 1, 'name' => 'Ana'], ['id' => 2, 'name' => 'Bruno'], ['id' => 3, 'name' => 'Caio']]);
        $people->fetchAssociative();

        self::assertSame([3, 2], [$people->rowCount(), $people->columnCount()], 'reading a row does not change them');
        self::assertSame([0, 0], [(new CachedResult([]))->rowCount(), (new CachedResult([]))->columnCount()]);
    }

    #[Test]
    public function aFreedResultHasNoRowsLeft(): void
    {
        $result = new CachedResult([['id' => 1], ['id' => 2]]);
        $result->fetchAssociative();

        $result->free();

        self::assertSame([false, [], 0], [$result->fetchAssociative(), $result->fetchAllAssociative(), $result->rowCount()]);
    }

    /** @param \Closure(Result): mixed $read */
    private static function assertReads(mixed $expected, string $sql, \Closure $read): void
    {
        $connection = Sqlite::connection();
        $profile = new CacheProfile(cache: new ArrayCache());
        $cached = static fn(): Result => $connection->executeCacheQuery(sql: $sql, params: [], types: [], cacheProfile: $profile);

        self::assertSame($expected, $read($connection->executeQuery($sql)), 'from the driver');
        self::assertSame($expected, $read($cached()), 'from the query that fills the store');
        self::assertSame($expected, $read($cached()), 'from the store');
    }
}
