<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Core\Connection\DefaultConnection;
use KaririCode\Database\Core\Type\ScalarValue;
use KaririCode\Database\Event\TransactionBegun;
use KaririCode\Database\Event\TransactionCommitted;
use KaririCode\Database\Tests\Support\Sqlite;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

#[CoversClass(DefaultConnection::class)]
final class TransactionEventFailureTest extends TestCase
{
    #[Test]
    #[Group('fail-closed')]
    public function failedBeginNotificationDoesNotLeaveOwnedTransactionOpen(): void
    {
        $failure = new \LogicException('Synthetic listener failure.');
        $connection = Sqlite::connection(dispatcher: $this->dispatcher(TransactionBegun::class, $failure));

        try {
            $connection->transactional(static fn(): never => throw new \LogicException('Callback must not run.'));
            self::fail('The listener failure must propagate.');
        } catch (\LogicException $caught) {
            self::assertSame($failure, $caught);
        }

        self::assertSame(0, $connection->transactionNestingLevel());
        $native = $connection->nativeConnection();
        self::assertInstanceOf(\PDO::class, $native);
        self::assertFalse($native->inTransaction());
    }

    #[Test]
    #[Group('fail-closed')]
    public function failedCommitNotificationPreservesCommittedWriteAndOriginalFailure(): void
    {
        $failure = new \LogicException('Synthetic listener failure.');
        $connection = Sqlite::connection(dispatcher: $this->dispatcher(TransactionCommitted::class, $failure));
        $connection->executeStatement('CREATE TABLE t (id INTEGER)');

        try {
            $connection->transactional(static fn(DefaultConnection $c): int => $c->executeStatement('INSERT INTO t VALUES (1)'));
            self::fail('The listener failure must propagate.');
        } catch (\LogicException $caught) {
            self::assertSame($failure, $caught);
        }

        self::assertSame(0, $connection->transactionNestingLevel());
        self::assertSame(1, ScalarValue::asInt($connection->executeQuery('SELECT COUNT(*) FROM t')->fetchOne(), 'integer'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function failedNestedCommitNotificationDoesNotRollBackCallerTransaction(): void
    {
        $failure = new \LogicException('Synthetic listener failure.');
        $connection = Sqlite::connection(dispatcher: $this->dispatcher(TransactionCommitted::class, $failure));
        $connection->executeStatement('CREATE TABLE t (id INTEGER)');
        $connection->beginTransaction();
        $connection->executeStatement('INSERT INTO t VALUES (1)');

        try {
            $connection->transactional(static fn(DefaultConnection $c): int => $c->executeStatement('INSERT INTO t VALUES (2)'));
            self::fail('The listener failure must propagate.');
        } catch (\LogicException $caught) {
            self::assertSame($failure, $caught);
        }

        self::assertSame(1, $connection->transactionNestingLevel());
        self::assertSame(2, ScalarValue::asInt($connection->executeQuery('SELECT COUNT(*) FROM t')->fetchOne(), 'integer'));
        $native = $connection->nativeConnection();
        self::assertInstanceOf(\PDO::class, $native);
        self::assertTrue($native->inTransaction());
        $connection->rollBack();
    }

    /** @param class-string $eventType */
    private function dispatcher(string $eventType, \LogicException $failure): EventDispatcherInterface
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function (object $event) use ($eventType, $failure): object {
            if ($event instanceof $eventType) {
                throw $failure;
            }

            return $event;
        });

        return $dispatcher;
    }
}
