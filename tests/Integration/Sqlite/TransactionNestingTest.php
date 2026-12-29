<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Contract\Middleware;
use KaririCode\Database\Core\Connection\DefaultConnection;
use KaririCode\Database\Core\Middleware\LoggingMiddleware;
use KaririCode\Database\Core\Middleware\ProfilingMiddleware;
use KaririCode\Database\Tests\Support\RecordingLogger;
use KaririCode\Database\Tests\Support\Sqlite;
use KaririCode\Database\Core\Type\ScalarValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** begin and commit/rollback must use the same savepoint name. */
final class TransactionNestingTest extends TestCase
{
    #[Test]
    public function threeLevelsCommit(): void
    {
        $c = Sqlite::connection();
        $c->executeStatement('CREATE TABLE t (id INTEGER PRIMARY KEY)');
        $c->beginTransaction();
        $c->beginTransaction();
        $c->beginTransaction();
        $c->executeStatement('INSERT INTO t (id) VALUES (1)');
        $c->commit();
        $c->commit();
        $c->commit();
        self::assertSame(1, ScalarValue::asInt($c->executeQuery('SELECT COUNT(*) FROM t')->fetchOne(), 'integer'));
        self::assertFalse($c->isTransactionActive());
    }

    #[Test]
    public function innerRollbackKeepsOuterWork(): void
    {
        $c = Sqlite::connection();
        $c->executeStatement('CREATE TABLE t (id INTEGER PRIMARY KEY)');
        $c->beginTransaction();
        $c->executeStatement('INSERT INTO t (id) VALUES (1)');
        $c->beginTransaction();
        $c->executeStatement('INSERT INTO t (id) VALUES (2)');
        $c->rollBack();
        $c->commit();
        self::assertSame('1', ScalarValue::asString($c->executeQuery('SELECT GROUP_CONCAT(id) FROM t')->fetchOne(), 'string'));
    }

    /** @return iterable<string, array{list<Middleware>}> those that stand between a connection and its session */
    public static function middlewareOfASession(): iterable
    {
        yield 'none' => [[]];
        yield 'logging' => [[new LoggingMiddleware(new RecordingLogger())]];
        yield 'profiling' => [[new ProfilingMiddleware()]];
    }

    /**
     * The nested transaction had finished: its savepoint is released, but nothing is committed yet.
     *
     * @param list<Middleware> $middlewares
     */
    #[DataProvider('middlewareOfASession')]
    #[Group('fail-closed')]
    #[Test]
    public function anExceptionUndoesTheWritesOfNestedTransactionsToo(array $middlewares): void
    {
        $c = Sqlite::connection($middlewares);
        $c->executeStatement('CREATE TABLE t (id INTEGER PRIMARY KEY)');
        $c->transactional(static fn(DefaultConnection $c): int => $c->insert('t', ['id' => 1]));
        $refused = new \DomainException('the payment was refused');

        try {
            $c->transactional(static function (DefaultConnection $c) use ($refused): void {
                $c->insert('t', ['id' => 2]);
                $c->transactional(static fn(DefaultConnection $c): int => $c->insert('t', ['id' => 3]));

                throw $refused;
            });
            self::fail('the exception was swallowed');
        } catch (\DomainException $e) {
            self::assertSame($refused, $e);
        }

        self::assertFalse($c->isTransactionActive());
        self::assertSame([1], $c->executeQuery('SELECT id FROM t')->fetchFirstColumn(), 'what was committed before it stays');
    }

    #[Test]
    public function nestedTransactional(): void
    {
        $c = Sqlite::connection();
        $c->executeStatement('CREATE TABLE t (id INTEGER PRIMARY KEY)');
        $c->transactional(fn() => $c->transactional(fn() => $c->executeStatement('INSERT INTO t (id) VALUES (7)')));
        self::assertSame(1, ScalarValue::asInt($c->executeQuery('SELECT COUNT(*) FROM t')->fetchOne(), 'integer'));
    }
}
