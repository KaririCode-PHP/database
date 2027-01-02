<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Contract\Result;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\Core\Connection\DefaultConnection;
use KaririCode\Database\Core\Connection\ObservedResult;
use KaririCode\Database\Core\Platform\MySqlPlatform;
use KaririCode\Database\Exception\DeadlockException;
use KaririCode\Database\Tests\Support\ScriptedSession;
use KaririCode\Database\ValueObject\ConnectionParams;
use KaririCode\Database\ValueObject\PlatformVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** ADR-005: a server may send its failure with the rows, after the answer to the statement; the servers' side is in tests/Integration/Server. */
#[CoversClass(ObservedResult::class)]
#[CoversClass(DefaultConnection::class)]
final class ObservedResultTest extends TestCase
{
    /** @return iterable<string, array{\Closure(Result): mixed}> */
    public static function waysToRead(): iterable
    {
        yield 'fetchAssociative()' => [static fn(Result $r): array|false => $r->fetchAssociative()];
        yield 'fetchNumeric()' => [static fn(Result $r): array|false => $r->fetchNumeric()];
        yield 'fetchOne()' => [static fn(Result $r): mixed => $r->fetchOne()];
        yield 'fetchAllAssociative()' => [static fn(Result $r): array => $r->fetchAllAssociative()];
        yield 'fetchAllNumeric()' => [static fn(Result $r): array => $r->fetchAllNumeric()];
        yield 'fetchFirstColumn()' => [static fn(Result $r): array => $r->fetchFirstColumn()];
        yield 'fetchAllKeyValue()' => [static fn(Result $r): array => $r->fetchAllKeyValue()];
        yield 'fetchAllAssociativeIndexed()' => [static fn(Result $r): array => $r->fetchAllAssociativeIndexed()];
        yield 'iterateAssociative()' => [static fn(Result $r): array => iterator_to_array($r->iterateAssociative())];
        yield 'iterateNumeric()' => [static fn(Result $r): array => iterator_to_array($r->iterateNumeric())];
        yield 'iterateColumn()' => [static fn(Result $r): array => iterator_to_array($r->iterateColumn(1))];
        yield 'iterateKeyValue()' => [static fn(Result $r): array => iterator_to_array($r->iterateKeyValue())];
        yield 'iterateAssociativeIndexed()' => [static fn(Result $r): array => iterator_to_array($r->iterateAssociativeIndexed())];
    }

    /** @param \Closure(Result): mixed $read */
    #[DataProvider('waysToRead')]
    #[Group('fail-closed')]
    #[Test]
    public function aFailureAmongTheRowsEndsTheTransaction(\Closure $read): void
    {
        $deadlock = DeadlockException::brokenByServer();
        $connection = new DefaultConnection(new ScriptedSession(result: $this->failingWith($deadlock)), new MySqlPlatform(new PlatformVersion('mysql', 8)));

        $connection->beginTransaction();
        $result = $connection->executeQuery('SELECT');
        self::assertTrue($connection->isTransactionActive(), 'the answer to the statement brought no failure');
        self::assertSame($deadlock, self::failureOf(static fn(): mixed => $read($result)));

        self::assertFalse($connection->isTransactionActive());
        self::assertSame($deadlock, self::failureOf(static fn(): int => $connection->executeStatement('INSERT'))?->getPrevious());
    }

    /** @param \Closure(Result): mixed $read */
    #[DataProvider('waysToRead')]
    #[Test]
    public function theRowsAreTheSameInsideATransaction(\Closure $read): void
    {
        $connection = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
        $sql = "SELECT 1 AS id, 'Ana' AS name, 30 AS age UNION ALL SELECT 2, 'Bruno', 41";
        $outside = $read($connection->executeQuery($sql));

        self::assertNotEmpty($outside);
        self::assertSame($outside, $connection->transactional(static fn(DefaultConnection $c): mixed => $read($c->executeQuery($sql))));
    }

    #[Test]
    public function theCountsAndTheReleaseAreThoseOfTheDriver(): void
    {
        $driver = $this->createMock(Result::class);
        $driver->method('rowCount')->willReturn(3);
        $driver->method('columnCount')->willReturn(2);
        $driver->expects(self::once())->method('free');
        $connection = new DefaultConnection(new ScriptedSession(result: $driver), new MySqlPlatform(new PlatformVersion('mysql', 8)));

        $connection->beginTransaction();
        $result = $connection->executeQuery('SELECT');
        $result->free();

        self::assertSame([3, 2], [$result->rowCount(), $result->columnCount()]);
    }

    private function failingWith(\Throwable $failure): Result
    {
        $rows = static function () use ($failure): \Generator {
            yield ['id' => 1];

            throw $failure;
        };
        $result = $this->createStub(Result::class);

        foreach (['fetchAssociative', 'fetchNumeric', 'fetchOne', 'fetchAllAssociative', 'fetchAllNumeric', 'fetchFirstColumn', 'fetchAllKeyValue', 'fetchAllAssociativeIndexed'] as $fetch) {
            $result->method($fetch)->willThrowException($failure);
        }

        foreach (['iterateAssociative', 'iterateNumeric', 'iterateColumn', 'iterateKeyValue', 'iterateAssociativeIndexed'] as $iterate) {
            $result->method($iterate)->willReturnCallback($rows);
        }

        return $result;
    }

    private static function failureOf(\Closure $operation): ?\Throwable
    {
        try {
            $operation();
        } catch (\Throwable $e) {
            return $e;
        }

        return null;
    }
}
