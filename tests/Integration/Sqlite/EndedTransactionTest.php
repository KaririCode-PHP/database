<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Contract\Middleware;
use KaririCode\Database\Core\Connection\DefaultConnection;
use KaririCode\Database\Core\Connection\ReadWriteConnection;
use KaririCode\Database\Core\Connection\ServerTransaction;
use KaririCode\Database\Core\Connection\TransactionBoundaries;
use KaririCode\Database\Core\Middleware\LoggingMiddleware;
use KaririCode\Database\Core\Middleware\ProfilingMiddleware;
use KaririCode\Database\Event\ConnectionError;
use KaririCode\Database\Event\TransactionBegun;
use KaririCode\Database\Event\TransactionCommitted;
use KaririCode\Database\Event\TransactionRolledBack;
use KaririCode\Database\Exception\QueryException;
use KaririCode\Database\Exception\TransactionException;
use KaririCode\Database\Tests\Support\RecordingDispatcher;
use KaririCode\Database\Tests\Support\RecordingLogger;
use KaririCode\Database\Tests\Support\Sqlite;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * ADR-005: when the server ends a transaction before its callers do,
 * nothing runs outside a transaction that they believe in. SQLite ends one
 * by itself on INSERT OR ROLLBACK; the servers have their own cases in
 * tests/Integration/Server.
 */
#[CoversClass(DefaultConnection::class)]
#[CoversClass(ReadWriteConnection::class)]
#[CoversClass(TransactionBoundaries::class)]
#[CoversClass(ServerTransaction::class)]
#[Group('fail-closed')]
final class EndedTransactionTest extends TestCase
{
    /** Row 1 exists, so this fails and takes the whole transaction with it. */
    private const string ENDING = 'INSERT OR ROLLBACK INTO t VALUES (1)';

    /** @return iterable<string, array{list<Middleware>}> those that stand between a connection and its session */
    public static function middlewareOfASession(): iterable
    {
        yield 'none' => [[]];
        yield 'logging' => [[new LoggingMiddleware(new RecordingLogger())]];
        yield 'profiling' => [[new ProfilingMiddleware()]];
    }

    /** @param list<Middleware> $middlewares */
    #[DataProvider('middlewareOfASession')]
    #[Test]
    public function theFailureReachesTheCallerAndTheConnectionStaysTransactional(array $middlewares): void
    {
        $connection = self::connection($middlewares);

        $failure = self::failureOf(static fn(): mixed => $connection->transactional(static function (DefaultConnection $c): mixed {
            $c->insert('t', ['id' => 2]);

            return $c->transactional(static fn(DefaultConnection $c): mixed => $c->transactional(static fn(DefaultConnection $c): int => $c->executeStatement(self::ENDING)));
        }));

        self::assertInstanceOf(QueryException::class, $failure);
        self::assertSame(6032, $failure->getCode(), 'the failure of the statement, not that of a rollback');
        self::assertNoTransaction($connection);

        $stopped = new \DomainException('stop');
        self::assertSame($stopped, self::failureOf(static fn(): mixed => $connection->transactional(static function (DefaultConnection $c) use ($stopped): never {
            $c->insert('t', ['id' => 3]);

            throw $stopped;
        })));
        self::assertSame([1], self::rows($connection));

        $connection->transactional(static fn(DefaultConnection $c): int => $c->insert('t', ['id' => 4]));
        self::assertSame([1, 4], self::rows($connection));
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function callbacksThatGoOn(): iterable
    {
        yield 'a nested transaction ended it' => [true, false];
        yield 'a statement ended it' => [false, false];
        yield 'and the callback rolls back by hand' => [false, true];
    }

    #[DataProvider('callbacksThatGoOn')]
    #[Test]
    public function aCallbackThatHidesTheFailureStoresNothing(bool $nested, bool $rollsBack): void
    {
        $connection = self::connection();
        $refused = [];

        // Not an arrow function, which would keep a copy of $refused.
        $goOn = static function (DefaultConnection $c) use ($nested, $rollsBack, &$refused): string {
            $c->insert('t', ['id' => 2]);
            $refused['ending'] = self::failureOf(static fn(): mixed => $nested
                ? $c->transactional(static fn(DefaultConnection $c): int => $c->executeStatement(self::ENDING))
                : $c->executeStatement(self::ENDING));
            self::assertNoTransaction($c);

            if ($rollsBack) {
                $c->rollBack();
            }

            foreach ([
                'insert' => static fn(): int => $c->insert('t', ['id' => 3]),
                'exec' => static fn(): int => $c->executeStatement('INSERT INTO t VALUES (3)'),
                'query' => static fn(): mixed => $c->executeQuery('SELECT 1'),
                'nested' => static fn(): mixed => $c->transactional(static fn(DefaultConnection $c): int => $c->insert('t', ['id' => 3])),
                'begin' => static fn() => $c->beginTransaction(),
                'commit' => static fn() => $c->commit(),
                'savepoint' => static fn() => $c->createSavepoint('own'),
                'release' => static fn() => $c->releaseSavepoint('own'),
                'back to a savepoint' => static fn() => $c->rollBackSavepoint('own'),
            ] as $name => $attempt) {
                $refused[$name] = self::failureOf($attempt);
            }

            self::assertTrue($c->ping(), 'ping() touches no row');

            return 'done';
        };
        $failure = self::failureOf(static fn(): mixed => $connection->transactional($goOn));

        $ending = array_shift($refused);
        self::assertSame(6032, $ending?->getCode());
        foreach ([...$refused, 'transactional' => $failure] as $name => $refusal) {
            self::assertInstanceOf(TransactionException::class, $refusal, $name);
            self::assertSame(6060, $refusal->getCode(), $name);
            self::assertSame($ending, $refusal->getPrevious(), "{$name}: the cause is kept");
        }
        self::assertNoTransaction($connection);
        self::assertSame([1], self::rows($connection), 'nothing was stored, and the connection answers again');
    }

    #[Test]
    public function byHandEachBoundaryIsEndedByTheUsualRollBack(): void
    {
        $connection = self::connection();

        $connection->beginTransaction();
        $connection->beginTransaction();
        $connection->insert('t', ['id' => 2]);
        self::assertSame(6032, self::failureOf(static fn(): int => $connection->executeStatement(self::ENDING))?->getCode());
        self::assertNoTransaction($connection);

        self::assertSame(6060, self::failureOf(static fn() => $connection->commit())?->getCode());
        $connection->rollBack();
        self::assertSame(6060, self::failureOf(static fn(): int => $connection->insert('t', ['id' => 3]))?->getCode(), 'the outer caller is not done');
        $connection->rollBack();

        self::assertSame(1, $connection->insert('t', ['id' => 4]), 'outside a transaction again');
        self::assertSame([1, 4], self::rows($connection));
        self::assertSame([6060, null], [self::failureOf(static fn() => $connection->rollBack())?->getCode(), self::failureOf(static fn() => $connection->rollBack())?->getPrevious()]);
    }

    #[Test]
    public function byHandACommitEndsTheOutermostBoundaryToo(): void
    {
        $connection = self::connection();

        $connection->beginTransaction();
        self::failureOf(static fn(): int => $connection->executeStatement(self::ENDING));
        self::assertSame(6060, self::failureOf(static fn() => $connection->commit())?->getCode());
        self::assertSame(1, $connection->insert('t', ['id' => 2]));

        $connection->rollBack();
        self::assertSame(6060, self::failureOf(static fn() => $connection->rollBack())?->getCode(), 'one rollBack() follows a refused commit, not two');
    }

    #[Test]
    public function aNestedTransactionalUnderATransactionByHandLeavesItToItsCaller(): void
    {
        $connection = self::connection();

        $connection->beginTransaction();
        $connection->insert('t', ['id' => 2]);
        self::failureOf(static fn(): mixed => $connection->transactional(static fn(DefaultConnection $c): int => $c->executeStatement(self::ENDING)));
        self::assertSame(6060, self::failureOf(static fn(): int => $connection->insert('t', ['id' => 3]))?->getCode());
        $connection->rollBack();

        self::assertSame([1], self::rows($connection));
    }

    #[Test]
    public function theEventsSayWhatTheServerDid(): void
    {
        $dispatcher = new RecordingDispatcher();
        $connection = self::connection(dispatcher: $dispatcher);

        self::failureOf(static fn(): mixed => $connection->transactional(static fn(DefaultConnection $c): mixed => $c->transactional(static fn(DefaultConnection $c): int => $c->executeStatement(self::ENDING))));

        self::assertEquals(
            [new TransactionBegun(1), new TransactionBegun(2), new TransactionRolledBack(0, false)],
            array_values(array_filter($dispatcher->events, static fn(object $e): bool => $e instanceof TransactionBegun || $e instanceof TransactionCommitted || $e instanceof TransactionRolledBack)),
        );
    }

    /** SQL of the caller may end the transaction too, and nobody knows then whether it stored anything. */
    #[Test]
    public function aTransactionEndedByItsOwnSqlIsNotReportedAsRolledBack(): void
    {
        $dispatcher = new RecordingDispatcher();
        $connection = self::connection(dispatcher: $dispatcher);

        $failure = self::failureOf(static fn(): mixed => $connection->transactional(static function (DefaultConnection $c): int {
            $c->insert('t', ['id' => 2]);
            $c->executeStatement('COMMIT');

            return $c->insert('t', ['id' => 3]);
        }));

        self::assertSame([6060, null], [$failure?->getCode(), $failure?->getPrevious()]);
        self::assertSame([1, 2], self::rows($connection));
        self::assertSame([], array_filter($dispatcher->events, static fn(object $e): bool => $e instanceof TransactionRolledBack || $e instanceof TransactionCommitted));
    }

    #[Test]
    public function aFailingListenerDoesNotReplaceTheFailure(): void
    {
        $dispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event instanceof ConnectionError || $event instanceof TransactionRolledBack ? throw new \LogicException('listener') : $event;
            }
        };
        $connection = self::connection(dispatcher: $dispatcher);

        $failure = self::failureOf(static fn(): mixed => $connection->transactional(static fn(DefaultConnection $c): int => $c->executeStatement(self::ENDING)));

        self::assertSame(6032, $failure?->getCode());
        self::assertNoTransaction($connection);
        self::assertSame([1], self::rows($connection));
    }

    /** The listener runs when the last boundary has ended, so it may write. */
    #[Test]
    public function aListenerOfTheRollbackMayUseTheConnection(): void
    {
        $dispatcher = new class implements EventDispatcherInterface {
            public ?DefaultConnection $connection = null;

            public function dispatch(object $event): object
            {
                if ($event instanceof TransactionRolledBack) {
                    $this->connection?->insert('t', ['id' => 99]);
                }

                return $event;
            }
        };
        $connection = $dispatcher->connection = self::connection(dispatcher: $dispatcher);

        self::assertSame(6032, self::failureOf(static fn(): mixed => $connection->transactional(static fn(DefaultConnection $c): int => $c->executeStatement(self::ENDING)))?->getCode());
        self::assertSame([1, 99], self::rows($connection));
    }

    /** SQLite keeps the transaction when a deferred key refuses the COMMIT: by hand it can be repaired and committed. */
    #[Test]
    public function aRefusedCommitThatLeavesTheTransactionOpenKeepsItsLevel(): void
    {
        $connection = self::connection();
        $connection->executeStatement('CREATE TABLE child (parent INTEGER REFERENCES t (id) DEFERRABLE INITIALLY DEFERRED)');

        $connection->beginTransaction();
        $connection->insert('child', ['parent' => 7]);
        self::assertSame(6033, self::failureOf(static fn() => $connection->commit())?->getCode());
        self::assertSame(1, $connection->transactionNestingLevel());
        $connection->insert('t', ['id' => 7]);
        $connection->commit();
        self::assertSame([1, 7], self::rows($connection));

        $orphan = static fn(DefaultConnection $c): int => $c->insert('child', ['parent' => 8]);
        self::assertSame(6033, self::failureOf(static fn(): mixed => $connection->transactional($orphan))?->getCode());
        self::assertNoTransaction($connection);
        self::assertSame([7], $connection->executeQuery('SELECT parent FROM child')->fetchFirstColumn());
    }

    #[Test]
    public function aFailureUndoesTheBoundariesThatTheCallbackLeftOpen(): void
    {
        $connection = self::connection();
        $stopped = new \DomainException('stop');

        self::assertSame($stopped, self::failureOf(static fn(): mixed => $connection->transactional(static function (DefaultConnection $c) use ($stopped): never {
            $c->beginTransaction();
            $c->insert('t', ['id' => 2]);

            throw $stopped;
        })));

        self::assertNoTransaction($connection);
        self::assertSame([1], self::rows($connection));
    }

    /** @return iterable<string, array{\Closure(DefaultConnection): void, list<int>}> how the callback ends its boundary, and the rows that stay */
    public static function boundariesEndedByHand(): iterable
    {
        yield 'committed' => [static function (DefaultConnection $c): void {
            $c->commit();
        }, [1, 2, 4]];
        yield 'rolled back' => [static function (DefaultConnection $c): void {
            $c->rollBack();
        }, [1, 4]];
    }

    /**
     * Each statement in between would be stored by itself, although the caller may get an error.
     *
     * @param \Closure(DefaultConnection): void $end
     * @param list<int> $rows
     */
    #[DataProvider('boundariesEndedByHand')]
    #[Group('fail-closed')]
    #[Test]
    public function aCallbackThatEndedItsTransactionRunsNoStatementUntilItBeginsAnotherOne(\Closure $end, array $rows): void
    {
        $connection = self::connection();

        $refused = $connection->transactional(static function (DefaultConnection $c) use ($end): array {
            $c->insert('t', ['id' => 2]);
            $end($c);
            $refused = [
                self::failureOf(static fn(): int => $c->insert('t', ['id' => 3]))?->getCode(),
                self::failureOf(static fn(): mixed => $c->executeQuery('SELECT max(id) FROM t')->fetchOne())?->getCode(),
                self::failureOf(static fn(): null => $c->createSavepoint('own'))?->getCode(),
            ];
            $c->beginTransaction();
            $c->insert('t', ['id' => 4]);

            return $refused;
        });

        self::assertSame([[6060, 6060, 6060], $rows], [$refused, self::rows($connection)]);
        self::assertNoTransaction($connection);
    }

    /** The transaction of the caller goes on, and a part of it is not stored under the name of the callback. */
    #[Group('fail-closed')]
    #[Test]
    public function aNestedCallbackThatEndedItsBoundaryRunsNoStatementInThatOfItsCaller(): void
    {
        $connection = self::connection();
        $connection->beginTransaction();

        $refused = $connection->transactional(static function (DefaultConnection $c): int|string|null {
            $c->rollBack();
            $refused = self::failureOf(static fn(): int => $c->insert('t', ['id' => 2]))?->getCode();
            $c->beginTransaction();
            $c->insert('t', ['id' => 3]);

            return $refused;
        });
        $connection->commit();

        self::assertSame([6060, [1, 3]], [$refused, self::rows($connection)]);
    }

    #[DataProvider('boundariesEndedByHand')]
    #[Test]
    public function aCallbackThatEndsTheTransactionByHandFailsWithoutAnotherOne(\Closure $end): void
    {
        $connection = self::connection();

        self::assertSame(6060, self::failureOf(static fn(): mixed => $connection->transactional($end))?->getCode());
        self::assertNoTransaction($connection);
        self::assertSame(1, $connection->insert('t', ['id' => 5]));
    }

    #[Test]
    public function aNestedCallbackThatCommitsByHandDoesNotCommitItsCaller(): void
    {
        $connection = self::connection();

        $connection->beginTransaction();
        $connection->insert('t', ['id' => 2]);
        self::assertSame(6060, self::failureOf(static fn(): mixed => $connection->transactional(static fn(DefaultConnection $c) => $c->commit()))?->getCode());
        self::assertSame(1, $connection->transactionNestingLevel(), 'the transaction of the caller is as it was');
        $connection->rollBack();

        self::assertSame([1], self::rows($connection));
    }

    /** The callback gave its boundary up by hand and opened another one below it. */
    #[Test]
    public function aNestedFailureEndsAlsoBelowTheBoundaryOfTheCallbackAroundIt(): void
    {
        $connection = self::connection();
        $connection->transactional(static function (DefaultConnection $c): void {
            $c->rollBack();
            self::assertSame(6032, self::failureOf(static fn(): mixed => $c->transactional(static fn(DefaultConnection $c): int => $c->executeStatement(self::ENDING)))?->getCode());
            $c->beginTransaction();
            $c->insert('t', ['id' => 2]);
        });

        self::assertNoTransaction($connection);
        self::assertSame([1, 2], self::rows($connection));
    }

    #[Test]
    public function whatTheCallbackLeavesOpenIsCommittedWithIt(): void
    {
        $connection = self::connection();
        $connection->transactional(static function (DefaultConnection $c): void {
            $c->beginTransaction();
            $c->insert('t', ['id' => 2]);
        });

        self::assertNoTransaction($connection);
        self::assertSame([1, 2], self::rows($connection));
    }

    /** With sticky false a read left the primary as soon as no transaction was active. */
    #[Test]
    public function noReplicaAnswersInsideATransactionThatIsOver(): void
    {
        $replica = self::connection();
        $connection = new ReadWriteConnection(self::connection(), [$replica], sticky: false);

        $failure = self::failureOf(static fn(): mixed => $connection->transactional(static function (DefaultConnection $primary) use ($connection): mixed {
            self::failureOf(static fn(): int => $primary->executeStatement(self::ENDING));
            $connection->ensureConnectedToReplica();

            return $connection->executeQuery('SELECT id FROM t')->fetchOne();
        }));

        self::assertSame(6060, $failure?->getCode());
        self::assertSame(1, $connection->executeQuery('SELECT id FROM t')->fetchOne());
    }

    #[Test]
    public function aReplicaAnswersAgainOnlyAfterTheTransaction(): void
    {
        $replica = self::connection();
        $connection = new ReadWriteConnection(self::connection(), [$replica]);
        $connection->beginTransaction();
        $connection->executeStatement('INSERT INTO t (id) VALUES (9)');
        $connection->ensureConnectedToReplica();
        $connection->commit();

        self::assertContains(9, $connection->executeQuery('SELECT id FROM t')->fetchFirstColumn(), 'the primary still answers');
        $connection->ensureConnectedToReplica();
        self::assertNotContains(9, $connection->executeQuery('SELECT id FROM t')->fetchFirstColumn());
    }

    /** @param list<Middleware> $middlewares */
    private static function connection(array $middlewares = [], ?EventDispatcherInterface $dispatcher = null): DefaultConnection
    {
        $connection = Sqlite::connection($middlewares, $dispatcher);
        $connection->executeStatement('CREATE TABLE t (id INTEGER PRIMARY KEY)');
        $connection->executeStatement('INSERT INTO t VALUES (1)');

        return $connection;
    }

    /** @return array<int, mixed> */
    private static function rows(DefaultConnection $connection): array
    {
        return $connection->executeQuery('SELECT id FROM t ORDER BY id')->fetchFirstColumn();
    }

    private static function assertNoTransaction(DefaultConnection $connection): void
    {
        $native = $connection->nativeConnection();
        self::assertInstanceOf(\PDO::class, $native);
        self::assertSame([0, false, false], [$connection->transactionNestingLevel(), $connection->isTransactionActive(), $native->inTransaction()]);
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
