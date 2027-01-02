<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Contract\Result;
use KaririCode\Database\Contract\Statement;
use KaririCode\Database\Core\Cache\CachedResult;
use KaririCode\Database\Core\Connection\DefaultConnection;
use KaririCode\Database\Core\Connection\ServerTransaction;
use KaririCode\Database\Core\Connection\TransactionBoundaries;
use KaririCode\Database\Core\Platform\MySqlPlatform;
use KaririCode\Database\Core\Platform\PostgreSqlPlatform;
use KaririCode\Database\Enum\TransactionIsolationLevel;
use KaririCode\Database\Event\ConnectionError;
use KaririCode\Database\Event\TransactionRolledBack;
use KaririCode\Database\Exception\ConnectionLostException;
use KaririCode\Database\Exception\DatabaseException;
use KaririCode\Database\Exception\DeadlockException;
use KaririCode\Database\Exception\ExecutionFailedException;
use KaririCode\Database\Exception\ForeignKeyViolationException;
use KaririCode\Database\Exception\InvalidStatementException;
use KaririCode\Database\Exception\LockTimeoutException;
use KaririCode\Database\Exception\TransactionException;
use KaririCode\Database\Exception\UniqueViolationException;
use KaririCode\Database\Tests\Support\RecordingDispatcher;
use KaririCode\Database\Tests\Support\ScriptedSession;
use KaririCode\Database\ValueObject\PlatformVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** ADR-005: how the connection learns what the server did with a transaction; the servers' side is in tests/Integration/Server. */
#[CoversClass(ServerTransaction::class)]
#[CoversClass(TransactionBoundaries::class)]
#[CoversClass(DefaultConnection::class)]
final class ServerTransactionTest extends TestCase
{
    /** @return iterable<string, array{string, DatabaseException, bool, list<string>, bool}> vendor, failure, whether the server still has the transaction, what the session gets next, whether a rollback is reported */
    public static function failedStatements(): iterable
    {
        foreach (['mysql', 'mariadb'] as $vendor) {
            yield "{$vendor}: a deadlock needs no question" => [$vendor, DeadlockException::brokenByServer(), false, ['ROLLBACK'], true];
            yield "{$vendor}: a timeout that kept the transaction" => [$vendor, LockTimeoutException::whileWaiting(), true, ['DO 0', 'COMMIT'], false];
            yield "{$vendor}: a timeout that ended it" => [$vendor, LockTimeoutException::whileWaiting(), false, ['DO 0'], true];
            yield "{$vendor}: an error that kept it" => [$vendor, UniqueViolationException::byStatement(), true, ['DO 0', 'COMMIT'], false];
            yield "{$vendor}: DDL that committed before it failed" => [$vendor, InvalidStatementException::refusedByServer(), false, ['DO 0'], false];
            yield "{$vendor}: a lost session" => [$vendor, ConnectionLostException::toServer(), false, ['ROLLBACK'], true];
        }
    }

    /** @param list<string> $next */
    #[DataProvider('failedStatements')]
    #[Group('fail-closed')]
    #[Test]
    public function aFailedStatementOfMySqlTellsWhetherTheTransactionIsOver(string $vendor, DatabaseException $failure, bool $kept, array $next, bool $reported): void
    {
        $session = new ScriptedSession(['FAIL' => static function (ScriptedSession $s) use ($failure, $kept): never {
            $s->open = $kept;

            throw $failure;
        }]);
        $events = new RecordingDispatcher();
        $connection = new DefaultConnection($session, new MySqlPlatform(new PlatformVersion($vendor, 10)), $events);

        $refused = self::failureOf(static fn(): mixed => $connection->transactional(static function (DefaultConnection $c) use ($failure): void {
            self::assertSame($failure, self::failureOf(static fn(): int => $c->executeStatement('FAIL')));
        }));

        self::assertSame(['BEGIN', 'FAIL', ...$next], $session->received);
        self::assertSame($kept ? null : 6060, $refused?->getCode());
        self::assertSame($kept ? null : $failure, $refused?->getPrevious());
        self::assertSame($reported ? 1 : 0, self::rollbacks($events));
        self::assertFalse($session->open);
    }

    /** @return iterable<string, array{DatabaseException, ?int}> what answers the question, and the refusal of the commit */
    public static function questionsWithoutAnAnswer(): iterable
    {
        yield 'an unbuffered result is open, and so is the transaction' => [ExecutionFailedException::inDriver(), null];
        yield 'the session is gone' => [ConnectionLostException::toServer(), 6060];
    }

    #[DataProvider('questionsWithoutAnAnswer')]
    #[Group('fail-closed')]
    #[Test]
    public function aQuestionThatFailsIsAnAnswerToo(DatabaseException $answer, ?int $refusal): void
    {
        $session = new ScriptedSession([
            'FAIL' => static fn(): never => throw ExecutionFailedException::inDriver(),
            'DO 0' => static fn(): never => throw $answer,
        ]);
        $connection = self::mySql($session);

        $connection->beginTransaction();
        self::failureOf(static fn(): int => $connection->executeStatement('FAIL'));

        self::assertSame($refusal, self::failureOf(static fn() => $connection->commit())?->getCode());
    }

    #[Group('fail-closed')]
    #[Test]
    public function aStatementThatCommittedEndsTheTransaction(): void
    {
        $session = new ScriptedSession(['CREATE' => static function (ScriptedSession $s): void {
            $s->open = false;
        }]);
        $connection = self::mySql($session);

        $refused = self::failureOf(static fn(): mixed => $connection->transactional(static function (DefaultConnection $c): int {
            $c->executeStatement('CREATE');

            return $c->executeStatement('INSERT');
        }));

        self::assertSame([6060, null], [$refused?->getCode(), $refused?->getPrevious()]);
        self::assertSame(['BEGIN', 'CREATE', 'DO 0'], $session->received);
    }

    #[Test]
    public function aSuccessfulStatementAsksNothing(): void
    {
        $session = new ScriptedSession();
        self::mySql($session)->transactional(static fn(DefaultConnection $c): int => $c->executeStatement('INSERT'));

        self::assertSame(['BEGIN', 'INSERT', 'COMMIT'], $session->received);
    }

    /** @return iterable<string, array{string, bool, bool}> the statement, whether PDO buffers its rows, and whether a failure may still follow its answer */
    public static function answers(): iterable
    {
        yield 'every row came with it' => ['SELECT id FROM orders', true, false];
        yield 'in lower case, over several lines' => ["\n    (select 1)\n    union (select 2) ;\n", true, false];
        yield 'with a common table expression' => ['WITH recent AS (SELECT 1) SELECT * FROM recent', true, false];
        yield 'rows of an INSERT' => ['INSERT INTO orders (id) VALUES (1) RETURNING id', true, false];
        yield 'rows from a file' => ["LOAD DATA LOCAL INFILE 'orders.csv' INTO TABLE orders SET state = ?", true, false];
        yield 'the plan of a query' => ['EXPLAIN SELECT id FROM orders', true, false];
        yield 'after a comment' => ["/* page 2; id's */ SELECT SQL_CALC_FOUND_ROWS id FROM orders LIMIT 10", true, false];
        yield 'after comments to the end of a line' => ["-- page 2;\n# don't cache\n  UPDATE orders SET state = 1", true, false];
        yield 'with a semicolon between quotes' => ["SELECT `a;b` FROM orders WHERE note = 'x;y' OR note = \"it's; z\"", true, false];
        yield 'with a quote in a comment' => ["SELECT id /* don't */ FROM orders", true, false];
        yield 'with a semicolon in a comment' => ["SELECT 'x;y', 6 / 2 - 1 /* don't; */ FROM orders -- page 2;", true, false];
        yield 'the rows are still on the server' => ['SELECT id FROM orders', false, true];
        yield 'a procedure goes on after its first result' => ['CALL close_the_day()', true, true];
        yield 'so does a block of MariaDB' => ['BEGIN NOT ATOMIC SELECT 1; DELETE FROM orders; END', true, true];
        yield 'two statements' => ['SELECT 1; DELETE FROM orders', true, true];
        yield 'two statements after a comment' => ["/* night */ SELECT ';'; DELETE FROM orders", true, true];
        yield 'two statements after a quote in a comment' => ["SELECT 1 /* it's */; CALL close_the_day('now') -- '", true, true];
        yield 'two statements after a quote in a comment of one line' => ["SELECT 1 -- it's\n; CALL close_the_day('now') -- '", true, true];
        yield 'a second one in a comment that MySQL runs' => ["SELECT ';' /*!80000 ; CALL close_the_day() */", true, true];
        yield 'a procedure after a comment' => ['/* night */ CALL close_the_day()', true, true];
        yield 'a procedure after an empty comment' => ["--\nCALL total(\n(SELECT 1))", true, true];
        yield 'a procedure in a comment that MySQL runs' => ['/*!80000 CALL close_the_day() */', true, true];
        yield 'one that MariaDB runs' => ['/*M! CALL close_the_day() */', true, true];
        yield 'quotes that depend on the sql_mode' => ["SELECT '\\'; CALL close_the_day(); -- '", true, true];
    }

    /** PDO drops a failure that comes after the last row somebody read, so the server is asked before anything follows. */
    #[DataProvider('answers')]
    #[Test]
    public function aStatementThatMayStillFailIsFollowedByAQuestion(string $sql, bool $buffered, bool $asked): void
    {
        $session = self::sessionWithRows($buffered);

        self::mySql($session)->transactional(static function (DefaultConnection $c) use ($sql): void {
            $c->executeQuery($sql);
            $c->executeStatement('UPDATE');
        });

        self::assertSame(['BEGIN', $sql, ...($asked ? ['DO 0'] : []), 'UPDATE', 'COMMIT'], $session->received);
    }

    /** @return iterable<string, array{\Closure(DefaultConnection): mixed}> */
    public static function whatFollowsAStatement(): iterable
    {
        yield 'a query' => [static fn(DefaultConnection $c): mixed => $c->executeQuery('SELECT')];
        yield 'a statement' => [static fn(DefaultConnection $c): mixed => $c->executeStatement('INSERT')];
        yield 'a commit' => [static function (DefaultConnection $c): void {
            $c->commit();
        }];
        yield 'a nested transaction' => [static function (DefaultConnection $c): void {
            $c->beginTransaction();
        }];
        yield 'a savepoint' => [static function (DefaultConnection $c): void {
            $c->createSavepoint('own');
        }];
        yield 'the release of a savepoint' => [static function (DefaultConnection $c): void {
            $c->releaseSavepoint('own');
        }];
        yield 'the way back to a savepoint' => [static function (DefaultConnection $c): void {
            $c->rollBackSavepoint('own');
        }];
        yield 'a lock' => [static function (DefaultConnection $c): void {
            $c->advisoryLock(7);
        }];
        yield 'a try of a lock' => [static fn(DefaultConnection $c): mixed => $c->tryAdvisoryLock(7)];
    }

    /** @param \Closure(DefaultConnection): mixed $next */
    #[DataProvider('whatFollowsAStatement')]
    #[Group('fail-closed')]
    #[Test]
    public function nothingFollowsAFailureThatNobodyRead(\Closure $next): void
    {
        $session = self::sessionWithRows(buffered: false);
        $connection = self::mySql($session);

        $connection->beginTransaction();
        $connection->executeQuery('SELECT');
        $session->open = false; // the server rolled back while it read the rows, and nobody asked for them

        self::assertSame(6060, self::failureOf(static fn(): mixed => $next($connection))?->getCode());
        self::assertSame(['BEGIN', 'SELECT', 'DO 0', 'DO 0'], $session->received);
        self::assertSame(0, $connection->transactionNestingLevel());
    }

    /** While the rows are being read the server answers no question, so it gets the same one later. */
    #[Group('fail-closed')]
    #[Test]
    public function theQuestionWaitsUntilTheRowsAreReleased(): void
    {
        $session = self::sessionWithRows(buffered: false, script: array_fill_keys(['DO 0', 'UPDATE'], static function (ScriptedSession $s): void {
            if ($s->open) {
                throw ExecutionFailedException::inDriver();
            }
        }));
        $connection = self::mySql($session);

        $connection->beginTransaction();
        $connection->executeQuery('SELECT');
        self::assertSame(6039, self::failureOf(static fn(): int => $connection->executeStatement('UPDATE'))?->getCode());
        self::assertSame(1, $connection->transactionNestingLevel());
        $session->open = false; // the last row brought the end of the transaction, and nobody read it

        self::assertSame(6060, self::failureOf(static fn(): int => $connection->executeStatement('UPDATE'))?->getCode());
    }

    /** The other session sees nothing until COMMIT, so a refused RELEASE is a refused operation. */
    #[Group('fail-closed')]
    #[Test]
    public function aRefusedReleaseOfASavepointReachesTheCaller(): void
    {
        $refusal = ExecutionFailedException::inDriver();
        $session = new ScriptedSession(['RELEASE SAVEPOINT kariricode_sp_2' => static fn(): never => throw $refusal]);
        $connection = self::mySql($session);

        $connection->beginTransaction();
        self::assertSame($refusal, self::failureOf(static fn(): mixed => $connection->transactional(static fn(): bool => true)));

        self::assertSame(['BEGIN', 'SAVEPOINT kariricode_sp_2', 'RELEASE SAVEPOINT kariricode_sp_2', 'DO 0', 'ROLLBACK TO SAVEPOINT kariricode_sp_2'], $session->received);
        self::assertSame(1, $connection->transactionNestingLevel(), 'the transaction of the caller is intact');
    }

    /** Without its savepoint the nested part cannot be undone alone, so everything is. */
    #[Group('fail-closed')]
    #[Test]
    public function aMissingSavepointUndoesTheWholeTransaction(): void
    {
        $missing = InvalidStatementException::refusedByServer();
        $session = new ScriptedSession(['ROLLBACK TO SAVEPOINT kariricode_sp_2' => static fn(): never => throw $missing]);
        $events = new RecordingDispatcher();
        $connection = new DefaultConnection($session, new MySqlPlatform(new PlatformVersion('mysql', 8)), $events);
        $stopped = new \DomainException('stop');

        $connection->beginTransaction();
        self::assertSame($stopped, self::failureOf(static fn(): mixed => $connection->transactional(static fn(): never => throw $stopped)));
        self::assertSame(['ROLLBACK TO SAVEPOINT kariricode_sp_2', 'DO 0', 'ROLLBACK'], array_slice($session->received, 2));
        self::assertSame(0, $connection->transactionNestingLevel());
        self::assertSame($missing, self::failureOf(static fn(): int => $connection->executeStatement('INSERT'))?->getPrevious());
        self::assertSame(0, self::rollbacks($events), 'the caller is not done');
        $connection->rollBack();

        self::assertSame(1, self::rollbacks($events));
    }

    #[Group('fail-closed')]
    #[Test]
    public function aFailedRollBackDoesNotReplaceTheFailure(): void
    {
        $session = new ScriptedSession(['ROLLBACK' => static fn(): never => throw ConnectionLostException::toServer()]);
        $events = new RecordingDispatcher();
        $connection = new DefaultConnection($session, new MySqlPlatform(new PlatformVersion('mysql', 8)), $events);
        $stopped = new \DomainException('stop');

        self::assertSame($stopped, self::failureOf(static fn(): mixed => $connection->transactional(static fn(): never => throw $stopped)));
        self::assertSame(0, $connection->transactionNestingLevel());
        self::assertSame(0, self::rollbacks($events));
    }

    /** @return iterable<string, array{DatabaseException, int}> */
    public static function refusedCommits(): iterable
    {
        yield 'refused, so nothing is stored' => [DeadlockException::brokenByServer(), 1];
        yield 'lost, so nobody knows' => [ConnectionLostException::toServer(), 0];
    }

    #[DataProvider('refusedCommits')]
    #[Group('fail-closed')]
    #[Test]
    public function aFailedCommitReportsARollbackOnlyWhenThereWasOne(DatabaseException $failure, int $reported): void
    {
        $session = new ScriptedSession(['COMMIT' => static function (ScriptedSession $s) use ($failure): never {
            $s->open = false;

            throw $failure;
        }]);
        $events = new RecordingDispatcher();
        $connection = new DefaultConnection($session, new MySqlPlatform(new PlatformVersion('mysql', 8)), $events);

        self::assertSame($failure, self::failureOf(static fn(): mixed => $connection->transactional(static fn(): bool => true)));
        self::assertSame([0, $reported], [$connection->transactionNestingLevel(), self::rollbacks($events)]);
        self::assertSame(6060, self::failureOf(static fn() => $connection->rollBack())?->getCode(), 'transactional() leaves nothing to roll back');
    }

    #[Group('fail-closed')]
    #[Test]
    public function postgreSqlIsAskedBeforeACommitThatItWouldTurnIntoARollback(): void
    {
        $duplicate = UniqueViolationException::byStatement();
        $session = new ScriptedSession([
            'FAIL' => static fn(): never => throw $duplicate,
            'SELECT 1' => static fn(): never => throw ExecutionFailedException::inDriver(),
        ]);
        $events = new RecordingDispatcher();
        $connection = new DefaultConnection($session, new PostgreSqlPlatform(new PlatformVersion('postgresql', 16)), $events);

        $connection->beginTransaction();
        $connection->executeStatement('INSERT');
        self::failureOf(static fn(): int => $connection->executeStatement('FAIL'));
        $refused = self::failureOf(static fn() => $connection->commit());

        self::assertInstanceOf(TransactionException::class, $refused);
        self::assertSame([6062, $duplicate], [$refused->getCode(), $refused->getPrevious()]);
        self::assertSame(['BEGIN', 'INSERT', 'FAIL', 'SELECT 1', 'ROLLBACK'], $session->received);
        self::assertSame([0, 1], [$connection->transactionNestingLevel(), self::rollbacks($events)]);
        $connection->rollBack();
        self::assertSame(1, self::rollbacks($events), 'the rollback was reported once');
    }

    /** @return iterable<string, array{string, \Closure(DefaultConnection): mixed}> the calls that are no statement of the caller, and what the session gets */
    public static function otherCallsToTheServer(): iterable
    {
        yield 'lastInsertId()' => ['LAST ID', static fn(DefaultConnection $c): string => $c->lastInsertId()];
        yield 'setTransactionIsolation()' => [
            "SET default_transaction_isolation TO 'serializable'",
            static function (DefaultConnection $c): void {
                $c->setTransactionIsolation(TransactionIsolationLevel::Serializable);
            },
        ];
    }

    /** @param \Closure(DefaultConnection): mixed $call */
    #[DataProvider('otherCallsToTheServer')]
    #[Group('fail-closed')]
    #[Test]
    public function everyCallThatFailsCountsAsAnErrorOfTheTransaction(string $sent, \Closure $call): void
    {
        $failure = ExecutionFailedException::inDriver();
        $session = new ScriptedSession([
            $sent => static fn(): never => throw $failure,
            'SELECT 1' => static fn(): never => throw ExecutionFailedException::inDriver(),
        ]);
        $connection = new DefaultConnection($session, new PostgreSqlPlatform(new PlatformVersion('postgresql', 16)));

        $connection->beginTransaction();
        $connection->executeStatement('INSERT');
        self::assertSame($failure, self::failureOf(static fn(): mixed => $call($connection)));
        $refused = self::failureOf(static fn() => $connection->commit());

        self::assertSame([6062, $failure], [$refused?->getCode(), $refused?->getPrevious()]);
        self::assertSame(['BEGIN', 'INSERT', $sent, 'SELECT 1', 'ROLLBACK'], $session->received);
    }

    /** ping() answers false and throws nothing, so the caller may go on to the commit. */
    #[Group('fail-closed')]
    #[Test]
    public function aFailedPingCountsAsAnErrorOfTheTransaction(): void
    {
        $session = new ScriptedSession(['SELECT 1' => static fn(): never => throw ExecutionFailedException::inDriver()]);
        $connection = new DefaultConnection($session, new PostgreSqlPlatform(new PlatformVersion('postgresql', 16)));

        $connection->beginTransaction();
        $connection->executeStatement('INSERT');

        self::assertFalse($connection->ping());
        self::assertSame(6062, self::failureOf(static fn() => $connection->commit())?->getCode());
    }

    /** What an earlier transaction stored is no loss of this one, so PostgreSQL gets the COMMIT. */
    #[Test]
    public function postgreSqlIsNotAskedForATransactionThatOnlyFailed(): void
    {
        $session = new ScriptedSession(['FAIL' => static fn(): never => throw UniqueViolationException::byStatement()]);
        $connection = new DefaultConnection($session, new PostgreSqlPlatform(new PlatformVersion('postgresql', 16)));

        $connection->transactional(static fn(DefaultConnection $c): int => $c->executeStatement('INSERT'));
        $connection->beginTransaction();
        self::failureOf(static fn(): int => $connection->executeStatement('FAIL'));
        $connection->commit();

        self::assertSame(['BEGIN', 'INSERT', 'COMMIT', 'BEGIN', 'FAIL', 'COMMIT'], $session->received);
    }

    /** MySQL undoes only the statement that failed, so its COMMIT stores the others. */
    #[Test]
    public function mySqlCommitsWhatSucceededBesideAFailedStatement(): void
    {
        $session = new ScriptedSession(['FAIL' => static fn(): never => throw UniqueViolationException::byStatement()]);
        $connection = self::mySql($session);

        $connection->beginTransaction();
        $connection->executeStatement('INSERT');
        self::assertSame(6032, self::failureOf(static fn(): int => $connection->executeStatement('FAIL'))?->getCode());
        $connection->commit();

        self::assertSame(['BEGIN', 'INSERT', 'FAIL', 'DO 0', 'COMMIT'], $session->received);
        self::assertSame(0, $connection->transactionNestingLevel());
    }

    /** ANALYZE TABLE answers with rows, and MySQL commits before it runs. */
    #[Group('fail-closed')]
    #[Test]
    public function theRowsOfAQueryThatCommittedAreReadAfterTheEndOfTheTransaction(): void
    {
        $session = self::sessionWithRows(buffered: true, script: ['ANALYZE TABLE orders' => static function (ScriptedSession $s): void {
            $s->open = false;
        }]);
        $connection = self::mySql($session);

        $connection->beginTransaction();
        $rows = $connection->executeQuery('ANALYZE TABLE orders');

        self::assertSame([['id' => 1], ['id' => 2]], $rows->fetchAllAssociative());
        self::assertSame(0, $connection->transactionNestingLevel());
        self::assertSame(6060, self::failureOf(static fn() => $connection->commit())?->getCode());
    }

    #[Group('fail-closed')]
    #[Test]
    public function aSavepointThatEndedTheTransactionOpensNoBoundary(): void
    {
        $session = new ScriptedSession(['SAVEPOINT kariricode_sp_2' => static function (ScriptedSession $s): void {
            $s->open = false;
        }]);
        $connection = self::mySql($session);

        $connection->beginTransaction();

        self::assertSame(6060, self::failureOf(static fn() => $connection->beginTransaction())?->getCode());
        self::assertSame(0, $connection->transactionNestingLevel());
    }

    /** Two callers are left when the third boundary has lost its savepoint. */
    #[Group('fail-closed')]
    #[Test]
    public function eachCallerAroundAMissingSavepointEndsItsBoundary(): void
    {
        $missing = InvalidStatementException::refusedByServer();
        $session = new ScriptedSession(['ROLLBACK TO SAVEPOINT kariricode_sp_3' => static fn(): never => throw $missing]);
        $connection = self::mySql($session);

        $connection->beginTransaction();
        $connection->beginTransaction();
        $connection->beginTransaction();

        self::assertSame($missing, self::failureOf(static fn() => $connection->rollBack()));
        foreach (['the second', 'the first'] as $caller) {
            self::assertSame(6060, self::failureOf(static fn(): int => $connection->executeStatement('INSERT'))?->getCode(), $caller);
            self::assertNull(self::failureOf(static fn() => $connection->rollBack()), $caller);
        }

        self::assertSame(1, $connection->executeStatement('INSERT'));
    }

    /** A nested call that did its own work does not give the callback around it its transaction back. */
    #[Group('fail-closed')]
    #[Test]
    public function aNestedCallAfterACommitByHandChangesNothingForItsCaller(): void
    {
        $session = new ScriptedSession();

        $refused = self::failureOf(static fn(): mixed => self::mySql($session)->transactional(static function (DefaultConnection $c): int {
            $c->commit();
            $c->transactional(static fn(): int => $c->executeStatement('NESTED'));

            return $c->executeStatement('INSERT');
        }));

        self::assertSame(6060, $refused?->getCode());
        self::assertSame(['BEGIN', 'COMMIT', 'BEGIN', 'NESTED', 'COMMIT'], $session->received, 'the INSERT would be stored by itself');
    }

    #[Test]
    public function aFailedStatementIsReportedWithItsSql(): void
    {
        $failure = ExecutionFailedException::inDriver();
        $events = new RecordingDispatcher();
        $connection = new DefaultConnection(new ScriptedSession(['FAIL' => static fn(): never => throw $failure]), new MySqlPlatform(new PlatformVersion('mysql', 8)), $events);

        self::failureOf(static fn(): int => $connection->executeStatement('FAIL'));
        self::failureOf(static fn(): Result => $connection->executeQuery('SELECT ?', [7]));

        self::assertCount(2, $events->events);
        [$statement, $query] = $events->events;
        self::assertInstanceOf(ConnectionError::class, $statement);
        self::assertInstanceOf(ConnectionError::class, $query);
        self::assertSame([$failure, 'FAIL'], [$statement->exception, $statement->sql]);
        self::assertSame(['SELECT ?', [7]], [$query->sql, $query->params]);
    }

    /** A driver of another kind has no handle to ask: only a lost session ends its transaction. */
    #[Group('fail-closed')]
    #[Test]
    public function aDriverWithoutAPdoHandleIsBelieved(): void
    {
        $refusal = ForeignKeyViolationException::byStatement();
        $session = $this->createMock(DriverConnection::class);
        $session->method('nativeConnection')->willReturn(new \stdClass());
        $session->method('commit')->willThrowException($refusal);
        $session->expects(self::once())->method('rollBack');
        $connection = new DefaultConnection($session, new PostgreSqlPlatform(new PlatformVersion('postgresql', 16)));

        $connection->beginTransaction();
        self::assertSame($refusal, self::failureOf(static fn() => $connection->commit()));
        self::assertSame(1, $connection->transactionNestingLevel());
        $connection->rollBack();
    }

    /** GET_LOCK answers 0 after a timeout and NULL after an error: neither is a lock. */
    #[Group('fail-closed')]
    #[Test]
    public function anAdvisoryLockThatTheServerRefusedIsAnException(): void
    {
        $result = $this->createMock(Result::class);
        $result->method('fetchOne')->willReturn(0, null, 1);
        $statement = $this->createMock(Statement::class);
        $statement->method('execute')->willReturn($result);
        $session = $this->createMock(DriverConnection::class);
        $session->method('prepare')->willReturn($statement);
        $connection = self::mySql($session);

        foreach (['a timeout', 'an error'] as $answer) {
            $refused = self::failureOf(static fn() => $connection->advisoryLock(7));
            self::assertInstanceOf(TransactionException::class, $refused, $answer);
            self::assertSame(6063, $refused->getCode(), $answer);
        }

        self::assertNull(self::failureOf(static fn() => $connection->advisoryLock(7)));
    }

    /** Outside the transaction PostgreSQL would release the lock at once; the release of a MySQL lock still has to work. */
    #[Group('fail-closed')]
    #[Test]
    public function noLockIsTakenAfterTheEndOfTheTransactionButOneIsReleased(): void
    {
        $result = $this->createMock(Result::class);
        $result->method('fetchOne')->willReturn(1);
        $statement = $this->createMock(Statement::class);
        $statement->method('execute')->willReturn($result);
        $session = $this->createMock(DriverConnection::class);
        $session->method('prepare')->willReturn($statement);
        $session->method('exec')->willThrowException(DeadlockException::brokenByServer());
        $connection = self::mySql($session);

        $connection->beginTransaction();
        self::failureOf(static fn(): int => $connection->executeStatement('UPDATE'));

        self::assertSame(6060, self::failureOf(static fn() => $connection->advisoryLock(7))?->getCode());
        self::assertSame(6060, self::failureOf(static fn(): bool => $connection->tryAdvisoryLock(7))?->getCode());
        self::assertTrue($connection->releaseAdvisoryLock(7));
    }

    /** @param array<string, \Closure(ScriptedSession): void> $script */
    private static function sessionWithRows(bool $buffered, array $script = []): ScriptedSession
    {
        $session = new ScriptedSession($script, new CachedResult([['id' => 1], ['id' => 2]]));
        $session->buffered = $buffered;

        return $session;
    }

    private static function mySql(DriverConnection $session): DefaultConnection
    {
        return new DefaultConnection($session, new MySqlPlatform(new PlatformVersion('mysql', 8)));
    }

    private static function rollbacks(RecordingDispatcher $events): int
    {
        return count(array_filter($events->events, static fn(object $e): bool => $e instanceof TransactionRolledBack && $e->nestingLevel === 0 && !$e->toSavepoint));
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
