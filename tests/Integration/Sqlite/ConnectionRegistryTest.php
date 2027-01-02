<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Contract\Driver;
use KaririCode\Database\Contract\Middleware;
use KaririCode\Database\Core\Cache\CachedResult;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\Core\Connection\ConnectionRegistry;
use KaririCode\Database\Exception\ConfigurationException;
use KaririCode\Database\Exception\ConnectionLostException;
use KaririCode\Database\Tests\Support\RecordingDispatcher;
use KaririCode\Database\Tests\Support\ScriptedSession;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** ADR-011; SPEC-001 §4.4: a connection is configured by name, opened on first use and kept until the registry drops it. */
#[CoversClass(ConnectionRegistry::class)]
final class ConnectionRegistryTest extends TestCase
{
    #[Test]
    public function aConnectionIsOpenedOnFirstUseAndKept(): void
    {
        $opened = new RecordingDispatcher();
        $registry = new ConnectionRegistry(['default' => 'sqlite:///:memory:', 'reporting' => 'sqlite:///:memory:'], new ConnectionFactory(eventDispatcher: $opened));
        self::assertSame([], $opened->events, 'the configuration opens nothing');

        $reporting = $registry->get('reporting');

        self::assertSame($reporting, $registry->get('reporting'));
        self::assertCount(1, $opened->events);
    }

    #[Test]
    public function theDefaultConnectionIsTheOneOfThatName(): void
    {
        $registry = self::registry();

        self::assertSame($registry->get('default'), $registry->defaultConnection());
        self::assertNotSame($registry->get('reporting'), $registry->defaultConnection());
    }

    #[Test]
    public function theNamesAreThoseOfTheConfiguration(): void
    {
        $registry = self::registry();
        $registry->get('reporting');

        self::assertSame(['default', 'reporting'], $registry->names());
        self::assertSame([true, true, false], [$registry->has('default'), $registry->has('reporting'), $registry->has('archive')]);
    }

    #[TestWith(['archive'])]
    #[TestWith(['Default'])]
    #[TestWith([''])]
    #[Group('fail-closed')]
    #[Test]
    public function aNameWithoutAConfigurationIsAFaultOfTheSetup(string $name): void
    {
        $registry = self::registry();

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(6018);

        $registry->get($name);
    }

    #[Group('fail-closed')]
    #[Test]
    public function noOtherConnectionStandsInForTheDefaultOne(): void
    {
        $registry = new ConnectionRegistry(['reporting' => 'sqlite:///:memory:']);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(6018);

        $registry->defaultConnection();
    }

    #[Test]
    public function aDroppedConnectionIsOpenedAgainAndTheOthersStay(): void
    {
        $registry = self::registry();
        [$default, $reporting] = [$registry->get('default'), $registry->get('reporting')];

        $registry->disconnect('default');
        $registry->disconnect('archive');

        self::assertNotSame($default, $registry->get('default'));
        self::assertSame($reporting, $registry->get('reporting'));
    }

    #[Test]
    public function everyConnectionCanBeDroppedAtOnce(): void
    {
        $registry = self::registry();
        [$default, $reporting] = [$registry->get('default'), $registry->get('reporting')];

        $registry->disconnectAll();

        self::assertSame(['configured' => ['default', 'reporting'], 'open' => []], $registry->__debugInfo());
        self::assertNotSame($default, $registry->get('default'));
        self::assertNotSame($reporting, $registry->get('reporting'));
    }

    #[Test]
    public function theHealthCheckAsksEachConnectionWhateverTheOthersAnswer(): void
    {
        $registry = new ConnectionRegistry([
            'default' => 'sqlite:///:memory:',
            'down' => new ConnectionParams(driver: 'pdo_mysql', host: '127.0.0.1', port: 1, database: 'shop'), // nothing listens on port 1
            'misspelt' => 'sqlte:///:memory:',
            'reporting' => new ConnectionParams(driver: 'pdo_sqlite'),
        ]);

        self::assertSame(['default' => true, 'down' => false, 'misspelt' => false, 'reporting' => true], $registry->healthCheck());
        self::assertSame([], (new ConnectionRegistry([]))->healthCheck());
    }

    /** README, "Limits": nothing reconnects by itself. */
    #[Test]
    public function aLostSessionIsReportedAsDownUntilItIsDropped(): void
    {
        $lost = new ScriptedSession(['SELECT 1' => static fn(): never => throw ConnectionLostException::toServer()], new CachedResult([]));
        $driver = $this->createStub(Driver::class);
        $driver->method('connect')->willReturn($lost, new ScriptedSession(result: new CachedResult([])));
        $middleware = $this->createStub(Middleware::class);
        $middleware->method('wrap')->willReturn($driver);
        $registry = new ConnectionRegistry(['default' => new ConnectionParams(driver: 'pdo_mysql')], new ConnectionFactory([$middleware]));

        $answers = [$registry->healthCheck(), $registry->healthCheck()];
        $registry->disconnect('default');
        $answers[] = $registry->healthCheck();

        self::assertSame([['default' => false], ['default' => false], ['default' => true]], $answers);
    }

    private static function registry(): ConnectionRegistry
    {
        return new ConnectionRegistry(['default' => 'sqlite:///:memory:', 'reporting' => new ConnectionParams(driver: 'pdo_sqlite')]);
    }
}
