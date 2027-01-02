<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Core\Connection\DefaultConnection;
use KaririCode\Database\Core\Platform\SqlitePlatform;
use KaririCode\Database\Exception\ExecutionFailedException;
use KaririCode\Database\ValueObject\PlatformVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(DefaultConnection::class)]
final class TransactionBeginFailureTest extends TestCase
{
    #[Test]
    #[Group('fail-closed')]
    public function failedDriverBeginDoesNotInventAnOpenTransaction(): void
    {
        $failure = ExecutionFailedException::inDriver();
        $driver = $this->createMock(DriverConnection::class);
        $driver->expects(self::once())->method('beginTransaction')->willThrowException($failure);
        $driver->expects(self::never())->method('rollBack');
        $connection = new DefaultConnection($driver, new SqlitePlatform(new PlatformVersion('sqlite', 3, 45)));

        try {
            $connection->transactional(static fn(): never => throw new \LogicException('Callback must not run.'));
            self::fail('The driver failure must propagate.');
        } catch (ExecutionFailedException $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertSame(0, $connection->transactionNestingLevel());
    }

    #[Test]
    #[Group('fail-closed')]
    public function failedSavepointDoesNotInventAnInnerTransaction(): void
    {
        $failure = ExecutionFailedException::inDriver();
        $driver = $this->createMock(DriverConnection::class);
        $driver->expects(self::once())->method('beginTransaction');
        $driver->expects(self::once())->method('exec')->with('SAVEPOINT kariricode_sp_2')->willThrowException($failure);
        $driver->expects(self::never())->method('rollBack');
        $connection = new DefaultConnection($driver, new SqlitePlatform(new PlatformVersion('sqlite', 3, 45)));
        $connection->beginTransaction();

        try {
            $connection->transactional(static fn(): never => throw new \LogicException('Callback must not run.'));
            self::fail('The driver failure must propagate.');
        } catch (ExecutionFailedException $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertSame(1, $connection->transactionNestingLevel());
    }
}
