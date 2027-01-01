<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Contract\Result;
use KaririCode\Database\Core\Cache\CachedResult;
use KaririCode\Database\Core\Cache\CacheProfile;
use KaririCode\Database\Core\Driver\Pdo\PdoResult;
use KaririCode\Database\Exception\TypeConversionException;
use KaririCode\Database\Tests\Support\ArrayCache;
use KaririCode\Database\Tests\Support\Sqlite;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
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
    private const string THREE_PEOPLE = "SELECT 1 AS id, 'Ana' AS name UNION ALL SELECT 2, 'Bruno' UNION ALL SELECT 3, 'Caio'";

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

    /** @return iterable<string, array{\Closure(Result): mixed, mixed}> the way, and what it gives after the first of three rows */
    public static function readsOfTheRest(): iterable
    {
        yield 'fetchAllAssociative()' => [static fn(Result $r): mixed => $r->fetchAllAssociative(), [['id' => 2, 'name' => 'Bruno'], ['id' => 3, 'name' => 'Caio']]];
        yield 'fetchAllNumeric()' => [static fn(Result $r): mixed => $r->fetchAllNumeric(), [[2, 'Bruno'], [3, 'Caio']]];
        yield 'fetchFirstColumn()' => [static fn(Result $r): mixed => $r->fetchFirstColumn(), [2, 3]];
        yield 'fetchAllKeyValue()' => [static fn(Result $r): mixed => $r->fetchAllKeyValue(), [2 => 'Bruno', 3 => 'Caio']];
        yield 'fetchAllAssociativeIndexed()' => [static fn(Result $r): mixed => $r->fetchAllAssociativeIndexed(), [2 => ['name' => 'Bruno'], 3 => ['name' => 'Caio']]];
        yield 'iterateAssociative()' => [static fn(Result $r): mixed => iterator_to_array($r->iterateAssociative()), [['id' => 2, 'name' => 'Bruno'], ['id' => 3, 'name' => 'Caio']]];
        yield 'iterateNumeric()' => [static fn(Result $r): mixed => iterator_to_array($r->iterateNumeric()), [[2, 'Bruno'], [3, 'Caio']]];
        yield 'iterateColumn()' => [static fn(Result $r): mixed => iterator_to_array($r->iterateColumn(1)), ['Bruno', 'Caio']];
        yield 'iterateKeyValue()' => [static fn(Result $r): mixed => iterator_to_array($r->iterateKeyValue()), [2 => 'Bruno', 3 => 'Caio']];
        yield 'iterateAssociativeIndexed()' => [static fn(Result $r): mixed => iterator_to_array($r->iterateAssociativeIndexed()), [2 => ['name' => 'Bruno'], 3 => ['name' => 'Caio']]];
    }

    /** @param \Closure(Result): mixed $read */
    #[DataProvider('readsOfTheRest')]
    #[Test]
    public function eachWayToReadGoesOnFromTheCurrentRowToTheEnd(\Closure $read, mixed $rest): void
    {
        self::assertReads([1, $rest, false], self::THREE_PEOPLE, static fn(Result $r): array => [$r->fetchOne(), $read($r), $r->fetchOne()]);
    }

    /** @return iterable<string, array{\Closure(Result): \Generator<mixed, mixed>}> */
    public static function iterations(): iterable
    {
        yield 'iterateAssociative()' => [static fn(Result $r): \Generator => $r->iterateAssociative()];
        yield 'iterateNumeric()' => [static fn(Result $r): \Generator => $r->iterateNumeric()];
        yield 'iterateColumn()' => [static fn(Result $r): \Generator => $r->iterateColumn()];
        yield 'iterateKeyValue()' => [static fn(Result $r): \Generator => $r->iterateKeyValue()];
        yield 'iterateAssociativeIndexed()' => [static fn(Result $r): \Generator => $r->iterateAssociativeIndexed()];
    }

    /** @param \Closure(Result): \Generator<mixed, mixed> $iterate */
    #[DataProvider('iterations')]
    #[Test]
    public function aLoopThatStopsEarlyLeavesTheRowsAfterIt(\Closure $iterate): void
    {
        self::assertReads([[2, 3], false], self::THREE_PEOPLE, static function (Result $r) use ($iterate): array {
            foreach ($iterate($r) as $_) {
                break;
            }

            return [$r->fetchFirstColumn(), $r->fetchOne()];
        });
    }

    #[Test]
    public function twoLoopsShareTheRows(): void
    {
        self::assertReads([1, 2, 3, false], self::THREE_PEOPLE, static function (Result $r): array {
            [$one, $other] = [$r->iterateColumn(), $r->iterateColumn()];
            $seen = [$one->current(), $other->current()];
            $one->next();

            return [...$seen, $one->current(), $r->fetchOne()];
        });
    }

    /** @return iterable<string, array{string, int|string}> the key as SQL, and as the loop gets it */
    public static function keysOfPairs(): iterable
    {
        yield 'a whole number' => ['7', 7];
        yield 'a text' => ["'BR'", 'BR'];
        yield 'a fraction, which no array takes as a key' => ['1.5', '1.5'];
        yield 'a fraction with all its digits' => ['0.1 + 0.2', '0.30000000000000004'];
    }

    #[DataProvider('keysOfPairs')]
    #[Test]
    public function theKeyOfAPairIsOneThatAnArrayTakes(string $sql, int|string $expected): void
    {
        self::assertReads([$expected], "SELECT {$sql} AS k, 'v' AS v", static function (Result $r): array {
            $keys = [];
            foreach ($r->iterateKeyValue() as $key => $_) {
                $keys[] = $key;
            }

            return $keys;
        });
    }

    /** @return iterable<string, array{\Closure(Result): mixed, mixed}> the way, and the read that follows the refusal of the first of two rows */
    public static function readsByAKey(): iterable
    {
        yield 'fetchAllKeyValue()' => [static fn(Result $r): mixed => $r->fetchAllKeyValue(), false];
        yield 'fetchAllAssociativeIndexed()' => [static fn(Result $r): mixed => $r->fetchAllAssociativeIndexed(), false];
        yield 'iterateKeyValue()' => [static fn(Result $r): mixed => iterator_to_array($r->iterateKeyValue()), 2];
        yield 'iterateAssociativeIndexed()' => [static fn(Result $r): mixed => iterator_to_array($r->iterateAssociativeIndexed()), 2];
    }

    /** @param \Closure(Result): mixed $read */
    #[DataProvider('readsByAKey')]
    #[Group('fail-closed')]
    #[Test]
    public function aNullIsNoKey(\Closure $read, mixed $next): void
    {
        self::assertReads([6120, $next], "SELECT NULL AS k, 'a' AS v UNION ALL SELECT 2, 'b'", static function (Result $r) use ($read): array {
            try {
                return [$read($r), 'not refused'];
            } catch (TypeConversionException $refusal) {
                return [$refusal->getCode(), $r->fetchOne()];
            }
        });
    }

    /** As array_filter() leaves them. */
    #[Test]
    public function theKeysOfTheRowsDoNotMatter(): void
    {
        $result = new CachedResult([3 => ['id' => 1], 7 => ['id' => 2]]);

        self::assertSame([1, [['id' => 2]], 1], [$result->fetchOne(), iterator_to_array($result->iterateAssociative()), $result->columnCount()]);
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

    /** @return iterable<string, array{\Closure(Result): mixed, mixed}> */
    public static function readsOfTwoColumnsOfOneName(): iterable
    {
        yield 'fetchOne()' => [static fn(Result $r): mixed => $r->fetchOne(), 1];
        yield 'fetchNumeric()' => [static fn(Result $r): mixed => $r->fetchNumeric(), [1, 'Ana', 7]];
        yield 'fetchAllNumeric()' => [static fn(Result $r): mixed => $r->fetchAllNumeric(), [[1, 'Ana', 7], [2, 'Bruno', 8]]];
        yield 'fetchFirstColumn()' => [static fn(Result $r): mixed => $r->fetchFirstColumn(), [1, 2]];
        yield 'fetchAllKeyValue()' => [static fn(Result $r): mixed => $r->fetchAllKeyValue(), [1 => 'Ana', 2 => 'Bruno']];
        yield 'iterateColumn()' => [static fn(Result $r): mixed => iterator_to_array($r->iterateColumn(2)), [7, 8]];
        yield 'columnCount()' => [static fn(Result $r): mixed => $r->columnCount(), 3];
        yield 'fetchAssociative(), which has room for one of them' => [static fn(Result $r): mixed => $r->fetchAssociative(), ['id' => 7, 'name' => 'Ana']];
    }

    /**
     * The store held associative rows, and the first of the two was lost.
     *
     * @param \Closure(Result): mixed $read
     */
    #[DataProvider('readsOfTwoColumnsOfOneName')]
    #[Test]
    public function twoColumnsOfOneNameAreBothKept(\Closure $read, mixed $expected): void
    {
        self::assertReads($expected, "SELECT 1 AS id, 'Ana' AS name, 7 AS id UNION ALL SELECT 2, 'Bruno', 8", $read);
    }

    /** PHP makes an integer of such a name, and array_slice() counted it anew. */
    #[Test]
    public function aNumberAsTheNameOfAColumnIsKeptBehindAKey(): void
    {
        $report = "SELECT 'north' AS region, 10 AS \"2024\", 12 AS \"2025\"";

        self::assertReads(['north' => [2024 => 10, 2025 => 12]], $report, static fn(Result $r): mixed => $r->fetchAllAssociativeIndexed());
        self::assertReads(['north' => [2024 => 10, 2025 => 12]], $report, static fn(Result $r): mixed => iterator_to_array($r->iterateAssociativeIndexed()));
    }

    /** @return iterable<string, array{mixed}> */
    public static function entriesOfAnotherShape(): iterable
    {
        yield 'the rows alone, as 5.x stored them' => [[['id' => 9]]];
        yield 'no rows, as 5.x stored them' => [[]];
        yield 'text' => ['rows'];
        yield 'names that are no list' => [['columns' => ['a' => 'id'], 'rows' => [[9]]]];
        yield 'a name that is no text' => [['columns' => [1], 'rows' => [[9]]]];
        yield 'rows that are no list' => [['columns' => ['id'], 'rows' => ['a' => [9]]]];
        yield 'a row that is no list' => [['columns' => ['id'], 'rows' => [['id' => 9]]]];
        yield 'a row of another length' => [['columns' => ['id'], 'rows' => [[9, 9]]]];
        yield 'no names' => [['rows' => [[9]]]];
    }

    #[DataProvider('entriesOfAnotherShape')]
    #[Group('fail-closed')]
    #[Test]
    public function anEntryOfAnotherShapeIsAMiss(mixed $entry): void
    {
        $cache = new ArrayCache();
        $profile = new CacheProfile(key: 'people', cache: $cache);
        $cache->set('people', $entry);

        self::assertSame([['id' => 1]], Sqlite::connection()->executeCacheQuery('SELECT 1 AS id', [], [], $profile)->fetchAllAssociative());
        self::assertSame(['columns' => ['id'], 'rows' => [[1]]], $cache->get('people'));
    }

    /** A result of another driver has one value for each name. */
    #[Test]
    public function aResultOfAnotherClassIsStoredByItsNames(): void
    {
        self::assertSame(['columns' => ['id', 'name'], 'rows' => [[1, 'Ana']]], CachedResult::whole(new CachedResult([['id' => 1, 'name' => 'Ana']])));
        self::assertSame(['columns' => [], 'rows' => []], CachedResult::whole(new CachedResult([])));
    }
}
