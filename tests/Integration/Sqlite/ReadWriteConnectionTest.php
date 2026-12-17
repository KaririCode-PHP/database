<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Core\Connection\ReadWriteConnection;
use KaririCode\Database\Tests\Support\Sqlite;
use PHPUnit\Framework\Attributes\DataProvider;
use KaririCode\Database\Core\Type\ScalarValue;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** ADR-006: sticky=true follows Doctrine DBAL 4.2; sticky=false follows Laravel 12's sticky option. */
final class ReadWriteConnectionTest extends TestCase
{
    /** @return iterable<string, array{bool, string, string}> */
    public static function cases(): iterable
    {
        foreach ([true, false] as $sticky) {
            $s = $sticky ? 'sticky' : 'not sticky';
            yield "{$s}: first read" => [$sticky, 'none', 'replica'];
            yield "{$s}: inside a transaction" => [$sticky, 'inside', 'primary'];
            yield "{$s}: after a commit" => [$sticky, 'commit', $sticky ? 'primary' : 'replica'];
            yield "{$s}: after a write" => [$sticky, 'write', $sticky ? 'primary' : 'replica'];
        }
    }

    #[DataProvider('cases')]
    #[Test]
    public function routesEachStepToThePrimaryOrTheReplica(bool $sticky, string $step, string $expected): void
    {
        $p = Sqlite::connection();
        $r = Sqlite::connection();
        foreach ([[$p, 'primary'], [$r, 'replica']] as [$conn, $who]) {
            $conn->executeStatement('CREATE TABLE who (n TEXT)');
            $conn->insert('who', ['n' => $who]);
        }
        $rw = new ReadWriteConnection($p, [$r], $sticky);
        $seen = match ($step) {
            'inside' => (function () use ($rw): string {
                $rw->beginTransaction();
                $v = ScalarValue::asString($rw->executeQuery('SELECT n FROM who')->fetchOne(), 'string');
                $rw->commit();
                return $v;
            })(),
            'commit' => (function () use ($rw): string {
                $rw->beginTransaction();
                $rw->commit();
                return ScalarValue::asString($rw->executeQuery('SELECT n FROM who')->fetchOne(), 'string');
            })(),
            'write' => (function () use ($rw): string {
                $rw->executeStatement('UPDATE who SET n = n');
                return ScalarValue::asString($rw->executeQuery('SELECT n FROM who')->fetchOne(), 'string');
            })(),
            default => ScalarValue::asString($rw->executeQuery('SELECT n FROM who')->fetchOne(), 'string'),
        };
        self::assertSame($expected, $seen);
    }
}
