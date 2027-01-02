<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Contract\QueryBuilder;
use KaririCode\Database\Core\Cache\CachedResult;
use KaririCode\Database\Core\Cache\CacheProfile;
use KaririCode\Database\Core\Connection\DefaultConnection;
use KaririCode\Database\Core\Connection\ReadWriteConnection;
use KaririCode\Database\Core\Platform\MySqlPlatform;
use KaririCode\Database\Core\Type\ScalarValue;
use KaririCode\Database\Enum\TransactionIsolationLevel;
use KaririCode\Database\Exception\ConnectionLostException;
use KaririCode\Database\Exception\NoActiveTransactionException;
use KaririCode\Database\Tests\Support\ArrayCache;
use KaririCode\Database\Tests\Support\DecoratedPrimary;
use KaririCode\Database\Tests\Support\ScriptedSession;
use KaririCode\Database\Tests\Support\Sqlite;
use KaririCode\Database\ValueObject\PlatformVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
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
            yield "{$s}: after a write of the query builder" => [$sticky, 'builder', $sticky ? 'primary' : 'replica'];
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
            'builder' => (function () use ($rw): string {
                $rw->createQueryBuilder()->update('who')->set('n', 'n')->executeStatement();
                return ScalarValue::asString($rw->executeQuery('SELECT n FROM who')->fetchOne(), 'string');
            })(),
            default => ScalarValue::asString($rw->executeQuery('SELECT n FROM who')->fetchOne(), 'string'),
        };
        self::assertSame($expected, $seen);
    }

    /** @return iterable<string, array{\Closure(ReadWriteConnection): mixed, list<string>}> the call, and the statements that the primary receives */
    public static function callsForThePrimary(): iterable
    {
        yield 'an insert' => [static fn(ReadWriteConnection $c): mixed => $c->insert('orders', ['total' => 5]), ['INSERT INTO orders (total) VALUES (?)']];
        yield 'an update' => [static fn(ReadWriteConnection $c): mixed => $c->update(table: 'orders', data: ['total' => 5], criteria: ['id' => 1]), ['UPDATE orders SET total = ? WHERE id = ?']];
        yield 'a delete' => [static fn(ReadWriteConnection $c): mixed => $c->delete('orders', ['id' => 1]), ['DELETE FROM orders WHERE id = ?']];
        yield 'a query of the builder' => [static fn(ReadWriteConnection $c): mixed => $c->createQueryBuilder()->select('id')->from('orders')->executeQuery(), ['SELECT id FROM orders']];
        yield 'a statement of the builder' => [static fn(ReadWriteConnection $c): mixed => $c->createQueryBuilder()->delete('orders')->where('id = 1')->executeStatement(), ['DELETE FROM orders WHERE id = 1']];
        yield 'a query of the builder in a transaction' => [static function (ReadWriteConnection $c): void {
            $c->beginTransaction();
            $c->createQueryBuilder()->select('id')->from('orders')->executeQuery();
            $c->commit();
        }, ['BEGIN', 'SELECT id FROM orders', 'COMMIT']];
        yield 'the last id' => [static fn(ReadWriteConnection $c): mixed => $c->lastInsertId(), ['LAST ID']];
        yield 'a ping' => [static fn(ReadWriteConnection $c): mixed => $c->ping(), ['SELECT 1']];
        yield 'a lock' => [static function (ReadWriteConnection $c): void {
            $c->advisoryLock(7);
        }, ["SELECT GET_LOCK('7', 31536000)"]];
        yield 'a try of a lock' => [static fn(ReadWriteConnection $c): mixed => $c->tryAdvisoryLock(7), ["SELECT GET_LOCK('7', 0)"]];
        yield 'the release of a lock' => [static fn(ReadWriteConnection $c): mixed => $c->releaseAdvisoryLock(7), ["SELECT RELEASE_LOCK('7')"]];
        yield 'the isolation level' => [static function (ReadWriteConnection $c): void {
            $c->setTransactionIsolation(TransactionIsolationLevel::Serializable);
        }, ['SET SESSION TRANSACTION ISOLATION LEVEL SERIALIZABLE']];
        yield 'a savepoint of its own' => [static function (ReadWriteConnection $c): void {
            $c->beginTransaction();
            $c->createSavepoint('own');
            $c->rollBackSavepoint('own');
            $c->releaseSavepoint('own');
            $c->rollBack();
        }, ['BEGIN', 'SAVEPOINT own', 'ROLLBACK TO SAVEPOINT own', 'RELEASE SAVEPOINT own', 'ROLLBACK']];
    }

    /**
     * @param \Closure(ReadWriteConnection): mixed $call
     * @param list<string> $received
     */
    #[DataProvider('callsForThePrimary')]
    #[Test]
    public function onlyThePrimaryReceivesTheCall(\Closure $call, array $received): void
    {
        [$primary, $replica] = [self::session(), self::session()];

        $call(new ReadWriteConnection(self::mySql($primary), [self::mySql($replica)]));

        self::assertSame([$received, []], [$primary->received, $replica->received]);
    }

    /** @return iterable<string, array{\Closure(ReadWriteConnection): mixed}> */
    public static function reads(): iterable
    {
        yield 'a query' => [static fn(ReadWriteConnection $c): mixed => $c->executeQuery('SELECT n FROM who')];
        yield 'a query with a result cache' => [static fn(ReadWriteConnection $c): mixed => $c->executeCacheQuery(
            sql: 'SELECT n FROM who',
            params: [],
            types: [],
            cacheProfile: new CacheProfile(cache: new ArrayCache()),
        )];
    }

    /** @param \Closure(ReadWriteConnection): mixed $read */
    #[DataProvider('reads')]
    #[Test]
    public function oneReplicaAnswersEveryReadUntilTheFirstWrite(\Closure $read): void
    {
        $primary = self::session();
        $replicas = [self::session(), self::session(), self::session()];
        $connection = new ReadWriteConnection(self::mySql($primary), array_map(self::mySql(...), $replicas));

        foreach (range(1, 4) as $_) {
            $read($connection);
        }

        $answers = array_map(static fn(ScriptedSession $replica): int => count($replica->received), $replicas);
        sort($answers);
        self::assertSame([[0, 0, 4], []], [$answers, $primary->received]);

        $connection->delete('who', ['n' => 1]);
        $read($connection);

        self::assertSame(['DELETE FROM who WHERE n = ?', 'SELECT n FROM who'], $primary->received);
    }

    /** @return iterable<string, array{\Closure(ReadWriteConnection): mixed}> */
    public static function stepsThatKeepTheReadsOnThePrimary(): iterable
    {
        yield 'an insert' => [static fn(ReadWriteConnection $c): mixed => $c->insert('who', ['n' => 'primary'])];
        yield 'an update' => [static fn(ReadWriteConnection $c): mixed => $c->update(table: 'who', data: ['n' => 'primary'], criteria: ['n' => 'primary'])];
        yield 'a delete' => [static fn(ReadWriteConnection $c): mixed => $c->delete('who', ['n' => 'nobody'])];
        yield 'an insert of the query builder' => [static fn(ReadWriteConnection $c): mixed => $c->createQueryBuilder()->insert('who')->values(['n' => 'primary'])->executeStatement()];
        yield 'a bulk insert of the query builder' => [static fn(ReadWriteConnection $c): mixed => $c->createQueryBuilder()->insert('who')->bulkValues([['n' => 'primary'], ['n' => 'primary']])->executeStatement()];
        yield 'a transaction that is undone' => [static function (ReadWriteConnection $c): void {
            $c->beginTransaction();
            $c->rollBack();
        }];
        yield 'the call that asks for it' => [static function (ReadWriteConnection $c): void {
            $c->ensureConnectedToPrimary();
        }];
    }

    /** @param \Closure(ReadWriteConnection): mixed $step */
    #[DataProvider('stepsThatKeepTheReadsOnThePrimary')]
    #[Test]
    public function theReadsStayOnThePrimaryUntilTheReplicaIsAskedFor(\Closure $step): void
    {
        $connection = new ReadWriteConnection(self::who('primary'), [self::who('replica')]);
        $read = static fn(): mixed => $connection->executeQuery('SELECT n FROM who')->fetchOne();

        self::assertSame('replica', $read());
        $step($connection);
        self::assertSame('primary', $read());
        $connection->ensureConnectedToReplica();
        self::assertSame('replica', $read());
    }

    #[Test]
    public function aQueryOfTheBuilderIsNoWrite(): void
    {
        $connection = new ReadWriteConnection(self::who('primary'), [self::who('replica')]);

        $answer = $connection->createQueryBuilder()->select('n')->from('who')->executeQuery()->fetchOne();

        self::assertSame('primary', $answer);
        self::assertSame('replica', $connection->executeQuery('SELECT n FROM who')->fetchOne());
    }

    #[Test]
    public function aBuilderReadsWhatItWroteAlsoWhenTheConnectionGoesBackToTheReplica(): void
    {
        $connection = new ReadWriteConnection(self::who('primary'), [self::who('replica')], sticky: false);
        $builder = $connection->createQueryBuilder();

        $builder->update('who')->set('n', "'written'")->executeStatement();

        self::assertSame('written', $builder->select('n')->from('who')->executeQuery()->fetchOne());
        self::assertSame('replica', $connection->executeQuery('SELECT n FROM who')->fetchOne());
    }

    #[Test]
    public function aPrimaryOfAnotherClassKeepsItsOwnBuilder(): void
    {
        $builder = self::createStub(QueryBuilder::class);
        $primary = self::createStub(Connection::class);
        $primary->method('createQueryBuilder')->willReturn($builder);

        self::assertSame($builder, (new ReadWriteConnection($primary, [self::who('replica')]))->createQueryBuilder());
    }

    #[Test]
    public function theTransactionIsThatOfThePrimary(): void
    {
        $primary = self::who('primary');
        $connection = new ReadWriteConnection($primary, [self::who('replica')]);
        $state = static fn(): array => [$connection->isTransactionActive(), $connection->transactionNestingLevel()];

        self::assertSame([false, 0], $state());
        $connection->beginTransaction();
        $connection->update(table: 'who', data: ['n' => 'changed'], criteria: ['n' => 'primary']);
        $connection->beginTransaction();
        self::assertSame([true, 2], $state());

        $connection->rollBack();
        $connection->rollBack();

        self::assertSame([false, 0], $state());
        self::assertSame('primary', $primary->executeQuery('SELECT n FROM who')->fetchOne(), 'the change was undone');
    }

    #[Test]
    public function theHandleTheLevelAndTheLastIdAreThoseOfThePrimary(): void
    {
        [$primary, $replica] = [self::who('primary'), self::who('replica')];
        $connection = new ReadWriteConnection($primary, [$replica]);

        $connection->insert('who', ['n' => 'second']);
        $connection->setTransactionIsolation(TransactionIsolationLevel::Serializable);

        self::assertSame($primary->nativeConnection(), $connection->nativeConnection());
        self::assertSame(['2', '1'], [$connection->lastInsertId(), $replica->lastInsertId()]);
        self::assertSame(TransactionIsolationLevel::Serializable, $connection->transactionIsolation());
        self::assertSame(TransactionIsolationLevel::ReadCommitted, $replica->transactionIsolation());
    }

    #[Test]
    public function aPingAsksThePrimaryOnly(): void
    {
        $down = static fn(): ScriptedSession => self::session(['SELECT 1' => static fn(): never => throw ConnectionLostException::toServer()]);

        self::assertFalse((new ReadWriteConnection(self::mySql($down()), [self::mySql(self::session())]))->ping());
        self::assertTrue((new ReadWriteConnection(self::mySql(self::session()), [self::mySql($down())]))->ping());
    }

    private static function who(string $server): DefaultConnection
    {
        $connection = Sqlite::connection();
        $connection->executeStatement('CREATE TABLE who (n TEXT)');
        $connection->insert('who', ['n' => $server]);

        return $connection;
    }

    /** @param array<string, \Closure(ScriptedSession): void> $script */
    private static function session(array $script = []): ScriptedSession
    {
        return new ScriptedSession($script, new CachedResult([['n' => 1]]));
    }

    private static function mySql(ScriptedSession $session): DefaultConnection
    {
        return new DefaultConnection($session, new MySqlPlatform(new PlatformVersion('mysql', 8)));
    }

    /** @return iterable<string, array{\Closure(DefaultConnection): Connection}> what stands around the primary */
    public static function primariesOfAnotherClass(): iterable
    {
        yield 'a decorator of the application' => [static fn(DefaultConnection $primary): Connection => new DecoratedPrimary($primary)];
        yield 'another ReadWriteConnection' => [static fn(DefaultConnection $primary): Connection => new ReadWriteConnection($primary, [self::who('inner replica')])];
    }

    /** @param \Closure(DefaultConnection): Connection $around */
    #[DataProvider('primariesOfAnotherClass')]
    #[Test]
    public function aWriteThroughTheBuilderOfSuchAPrimaryIsSeen(\Closure $around): void
    {
        $connection = new ReadWriteConnection($around(self::who('primary')), [self::who('replica')]);

        self::assertSame('replica', $connection->executeQuery('SELECT n FROM who')->fetchOne());
        $connection->createQueryBuilder()->update('who')->set('n', "'written'")->executeStatement();

        self::assertSame('written', $connection->executeQuery('SELECT n FROM who')->fetchOne());
    }

    /**
     * The server ended the transaction, and its callers are not done: a replica would answer outside of it.
     *
     * @param \Closure(DefaultConnection): Connection $around
     */
    #[DataProvider('primariesOfAnotherClass')]
    #[Group('fail-closed')]
    #[Test]
    public function noReplicaAnswersForSuchAPrimaryAfterItsTransaction(\Closure $around): void
    {
        $connection = new ReadWriteConnection($around(self::who('primary')), [self::who('replica')], sticky: false);

        $this->expectExceptionObject(NoActiveTransactionException::onConnection());
        $connection->transactional(static function (Connection $primary) use ($connection): mixed {
            $primary->commit();

            return $connection->executeQuery('SELECT n FROM who')->fetchOne();
        });
    }
}
