<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Tests\Support\Sqlite;
use KaririCode\Database\Core\Type\ScalarValue;
use KaririCode\Database\Exception\QueryException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BulkInsertTest extends TestCase
{
    #[Test]
    public function booleansKeepTheirPositionsInSparseRows(): void
    {
        $db = Sqlite::connection();
        $db->executeStatement('CREATE TABLE flags (label TEXT, active INTEGER)');
        $db->createQueryBuilder()->insert('flags')->bulkValues([
            ['label' => 'first', 'active' => false],
            ['label' => 'missing'],
            ['active' => true, 'label' => 'last'],
        ])->executeStatement();

        self::assertSame([0, null, 1], array_column($db->executeQuery('SELECT active FROM flags ORDER BY rowid')->fetchAllAssociative(), 'active'));
    }

    #[Test]
    public function aNegativeLimitIsRefusedBeforeExecution(): void
    {
        $this->expectException(QueryException::class);
        Sqlite::connection()->createQueryBuilder()->setMaxResults(-1);
    }

    #[Test]
    public function chunksRowsByPlaceholderLimit(): void
    {
        $c = Sqlite::connection();
        $cols = array_map(fn(int $i): string => "c{$i}", range(1, 10));
        $c->executeStatement('CREATE TABLE wide (' . implode(' INTEGER, ', $cols) . ' INTEGER)');
        $rows = array_map(fn(int $r): array => array_combine($cols, array_fill(0, 10, $r)), range(1, 250));
        self::assertSame(250, $c->createQueryBuilder()->insert('wide')->bulkValues($rows)->executeStatement());
        self::assertSame(250, ScalarValue::asInt($c->executeQuery('SELECT COUNT(*) FROM wide')->fetchOne(), 'integer'));
    }

    /** More columns than the limit per chunk must not produce array_chunk(…, 0). */
    #[Test]
    public function moreColumnsThanTheChunkBudget(): void
    {
        $c = Sqlite::connection();
        $cols = array_map(fn(int $i): string => "k{$i}", range(1, 1000));
        $c->executeStatement('CREATE TABLE huge (' . implode(' INTEGER, ', $cols) . ' INTEGER)');
        $rows = [array_combine($cols, array_fill(0, 1000, 1)), array_combine($cols, array_fill(0, 1000, 2))];
        self::assertSame(2, $c->createQueryBuilder()->insert('huge')->bulkValues($rows)->executeStatement());
    }
}
