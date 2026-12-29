<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Support;

use KaririCode\Database\Contract\Connection;
use PHPUnit\Framework\Assert;

/**
 * Writes, finds and deletes a row by values that read as SQL. Each travels
 * as a bound parameter through insert(), update(), delete() and each way
 * into the query builder, so it comes back unchanged and touches no other
 * row.
 */
trait HostileValues
{
    /** @return iterable<string, array{string}> */
    public static function valuesThatReadAsSql(): iterable
    {
        yield 'a quote that closes the string' => ["'); DROP TABLE kc_value; --"];
        yield 'an escaped quote' => ["\\' OR 1=1 -- "];
        yield 'an identifier quote' => ['" OR ""="` OR 1=1'];
        yield 'placeholders' => ['? :dcValue1 $1'];
        yield 'a condition' => ['0 OR 1=1'];
    }

    private static function assertIsData(Connection $connection, string $value): void
    {
        $connection->executeStatement('DROP TABLE IF EXISTS kc_value');
        $connection->executeStatement('CREATE TABLE kc_value (code VARCHAR(60) NOT NULL, note VARCHAR(60) NULL)');
        $connection->insert('kc_value', ['code' => 'other', 'note' => 'kept']);
        $connection->insert('kc_value', ['code' => $value]);
        $connection->createQueryBuilder()->insert('kc_value')->values(['code' => $value])->executeStatement();
        $connection->createQueryBuilder()->insert('kc_value')->bulkValues([['code' => $value]])->executeStatement();

        $updated = $connection->update('kc_value', ['note' => $value], ['code' => $value]);
        $qb = $connection->createQueryBuilder();
        $found = $qb->select('note')->from('kc_value')->where('code = ' . $qb->createNamedParameter($value))->executeQuery()->fetchFirstColumn();
        $set = $connection->createQueryBuilder();
        $changed = $set->update('kc_value')->set('note', $set->createNamedParameter("{$value}!"))->where('code = ' . $set->createNamedParameter($value))->executeStatement();
        $deleted = $connection->delete('kc_value', ['code' => $value, 'note' => "{$value}!"]);
        $left = $connection->executeQuery('SELECT code, note FROM kc_value')->fetchAllAssociative();
        $connection->executeStatement('DROP TABLE kc_value');

        Assert::assertSame([3, [$value, $value, $value], 3, 3], [$updated, $found, $changed, $deleted]);
        Assert::assertSame([['code' => 'other', 'note' => 'kept']], $left);
    }
}
