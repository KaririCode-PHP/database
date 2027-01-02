<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Server;

use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\Core\Connection\DefaultConnection;
use KaririCode\Database\Contract\QueryBuilder;
use KaririCode\Database\Contract\Result;
use KaririCode\Database\Contract\SchemaInspector;
use KaririCode\Database\Enum\ReferentialAction;
use KaririCode\Database\Exception\DatabaseException;
use KaririCode\Database\Exception\DatabaseNotFoundException;
use KaririCode\Database\Exception\QueryException;
use KaririCode\Database\Exception\TransactionException;
use KaririCode\Database\Core\Driver\PdoMySqlDriver;
use KaririCode\Database\Core\Middleware\TenancyMiddleware;
use KaririCode\Database\Core\Platform\MySqlPlatform;
use KaririCode\Database\Core\Schema\MySqlSchemaInspector;
use KaririCode\Database\Core\Type\ScalarValue;
use KaririCode\Database\ValueObject\ColumnMetadata;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/** Runs when KARIRICODE_DATABASE_MYSQL_URL holds a DSN such as mysql://user:pw@127.0.0.1:3306/db (MySQL or MariaDB). */
final class MySqlServerTest extends ServerTestCase
{
    #[Test]
    public function connectsAndDetectsTheVendor(): void
    {
        self::assertInstanceOf(MySqlPlatform::class, $this->connection->platform);
        $version = $this->connection->platform->version;
        self::assertTrue($version->isMySQL() || $version->isMariaDb());
        self::assertSame('utf8mb4', $this->connection->executeQuery('SELECT @@character_set_client')->fetchOne());
    }

    /** The test user may not create databases, so the tenant is the one that every user sees. */
    #[Test]
    public function tenancyRunsUseOnConnect(): void
    {
        $tenant = (new ConnectionFactory([new TenancyMiddleware(static fn(): string => 'information_schema')]))->createConnection(self::params());

        self::assertSame('information_schema', $tenant->executeQuery('SELECT DATABASE()')->fetchOne());
    }

    #[Group('fail-closed')]
    #[Test]
    public function aTenantWithoutADatabaseGetsNoConnection(): void
    {
        $this->expectException(DatabaseException::class);
        (new ConnectionFactory([new TenancyMiddleware(static fn(): string => 'kc_missing')]))->createConnection(self::params());
    }

    /** A name of more than 64 characters is an error of its own on both servers, whatever databases there are. */
    #[Group('fail-closed')]
    #[Test]
    #[TestWith(['x'])]
    #[TestWith(['é'], 'characters of two bytes')]
    #[TestWith(['ế'], 'characters of three bytes')]
    public function aTenantBeyondTheLimitOfTheServerGetsNoConnection(string $character): void
    {
        $factory = new ConnectionFactory([new TenancyMiddleware(static fn(): string => str_repeat($character, 65))]);
        $cause = $this->failureOf(static fn(): mixed => $factory->createConnection(self::params()))?->getPrevious();

        self::assertInstanceOf(\PDOException::class, $cause);
        self::assertContains($cause->errorInfo[1] ?? null, [1059, 1102], 'an identifier that is too long, or an incorrect name');
    }

    /** MySQL would open the database of the other tests with it; MariaDB refuses the name itself. */
    #[Group('fail-closed')]
    #[Test]
    public function aNameThatTheServerWouldCutOpensNoSession(): void
    {
        $name = self::params()->database . "\xFF";
        $attempts = [
            'tenant' => static fn(): mixed => (new ConnectionFactory([new TenancyMiddleware(static fn(): string => $name)]))->createConnection(self::params()),
            'database' => static fn(): mixed => self::connect(self::params(database: $name)),
        ];

        foreach ($attempts as $what => $attempt) {
            $refusal = $this->failureOf($attempt);

            self::assertSame(DatabaseNotFoundException::characterMySqlDrops()->getMessage(), $refusal?->getMessage(), $what);
        }
    }

    /** MySQL reads both after AND, as it does OR. */
    #[Group('fail-closed')]
    #[Test]
    #[TestWith(['a = 1 XOR b = 1'])]
    #[TestWith(['a = 1 || b = 1'])]
    public function theOtherOperatorsOfMySqlStayInTheirScope(string $predicate): void
    {
        self::assertStaysInItsScope($this->connection, static fn(QueryBuilder $q): QueryBuilder => $q->where('tenant = 1')->andWhere($predicate));
    }

    /** MySQL has it since 8.0.16 and MariaDB since 11.6. */
    #[Test]
    public function theAliasOfADeleteNeedsAServerThatKnowsIt(): void
    {
        $version = $this->connection->platform->version;
        $isKnown = version_compare("{$version->major}.{$version->minor}.{$version->patch}", $version->isMariaDb() ? '11.6.0' : '8.0.16', '>=');
        $this->createCodes('a', 'b');

        $failure = $this->failureOf(fn(): mixed => $this->connection->createQueryBuilder()->delete('kc_types', 'x')->where("x.code = 'a'")->executeStatement());

        self::assertSame($isKnown ? [null, ['b']] : [6030, ['a', 'b']], [$failure?->getCode(), $this->codes()]);
    }

    #[Test]
    public function columnCommentsAndTheNativeHandle(): void
    {
        $this->connection->executeStatement("CREATE TABLE kc_types (v INT NULL COMMENT 'reading in kelvin', w INT NULL)");

        $comments = [];
        foreach ($this->inspector()->listTableColumns('kc_types') as $column) {
            $comments[$column->name] = $column->comment;
        }

        self::assertSame(['v' => 'reading in kelvin', 'w' => null], $comments);
        self::assertInstanceOf(\Pdo\Mysql::class, $this->connection->nativeConnection());
    }

    /** Without a selected database DATABASE() is NULL: the inspector cannot guess one. */
    #[Test]
    public function theInspectorNeedsADatabase(): void
    {
        $base = self::params();
        $connection = self::connect(new ConnectionParams(driver: $base->driver, host: $base->host, port: $base->port, database: '', username: $base->username, password: $base->password, charset: $base->charset));

        $this->expectException(QueryException::class);
        $this->expectExceptionCode(6102);
        (new MySqlSchemaInspector($connection))->listTableNames();
    }

    /** @return iterable<string, array{bool}> */
    public static function depths(): iterable
    {
        yield 'in the outer transaction' => [false];
        yield 'in a nested one' => [true];
    }

    /** InnoDB rolls back the whole transaction of a deadlock's victim, savepoints included. */
    #[DataProvider('depths')]
    #[Group('fail-closed')]
    #[Test]
    public function aDeadlockStoresNothingAndTheOperationCanBeRepeated(bool $nested): void
    {
        $this->createRows();

        $failure = $this->failureOf(fn(): mixed => $this->connection->transactional(function (DefaultConnection $c) use ($nested): mixed {
            $c->insert('kc_parent', ['code' => 'lost']);

            return $nested ? $c->transactional($this->loseADeadlock(...)) : $this->loseADeadlock($c);
        }));

        self::assertInstanceOf(QueryException::class, $failure);
        self::assertSame(6035, $failure->getCode(), 'a retry policy knows this one');
        $this->assertNoTransaction();

        $stopped = $this->failureOf(fn(): mixed => $this->connection->transactional(static function (DefaultConnection $c): never {
            $c->insert('kc_parent', ['code' => 'stopped']);

            throw new \DomainException('stop');
        }));
        self::assertInstanceOf(\DomainException::class, $stopped);
        $this->connection->transactional(static fn(DefaultConnection $c): int => $c->insert('kc_parent', ['code' => 'repeated']));

        self::assertSame(['one', 'repeated', 'two'], $this->storedCodes());
    }

    /** MariaDB changes no row that another session changed after the first read, from 11.6.2 on. Other servers change the newer one. */
    #[Group('fail-closed')]
    #[Test]
    public function aRowThatChangedAfterTheSnapshotStoresNothingAndTheOperationCanBeRepeated(): void
    {
        if ($this->connection->executeQuery("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")->fetchNumeric() !== ['innodb_snapshot_isolation', 'ON']) {
            self::markTestSkipped('This server changes the newer row.');
        }

        $this->createRows();
        $other = self::connect(self::params());
        $attempt = 0;
        $operation = static function (DefaultConnection $c) use ($other, &$attempt): int {
            $c->insert('kc_parent', ['code' => 'attempt ' . ++$attempt]);
            $c->executeQuery('SELECT note FROM kc_parent WHERE id = 1')->fetchOne();

            if ($attempt === 1) {
                $other->executeStatement("UPDATE kc_parent SET note = 'other' WHERE id = 1");
            }

            return $c->executeStatement("UPDATE kc_parent SET note = 'test' WHERE id = 1");
        };

        self::assertSame(6035, $this->failureOf(fn(): mixed => $this->connection->transactional($operation))?->getCode(), 'a retry policy knows this one');
        $this->assertNoTransaction();
        self::assertSame(['one', 'two'], $this->storedCodes());

        self::assertSame(1, $this->connection->transactional($operation));
        self::assertSame(['attempt 2', 'one', 'two'], $this->storedCodes());
    }

    /** @return iterable<string, array{bool, bool}> whether the transaction is a nested one, and whether the rows bring the deadlock */
    public static function hiddenDeadlocks(): iterable
    {
        foreach (['in the outer transaction' => false, 'in a nested one' => true] as $where => $nested) {
            yield "{$where}, by a statement" => [$nested, false];
            yield "{$where}, among the rows of an unbuffered result" => [$nested, true];
        }
    }

    #[DataProvider('hiddenDeadlocks')]
    #[Group('fail-closed')]
    #[Test]
    public function aCallbackThatHidesADeadlockStoresNothing(bool $nested, bool $amongTheRows): void
    {
        $this->createRows();
        $lose = $amongTheRows ? $this->loseADeadlockAmongTheRows(...) : $this->loseADeadlock(...);
        $this->connection = $amongTheRows ? self::unbuffered() : $this->connection;
        $deadlock = null;

        $failure = $this->failureOf(function () use ($nested, $lose, &$deadlock): void {
            $this->connection->transactional(function (DefaultConnection $c) use ($nested, $lose, &$deadlock): void {
                $c->insert('kc_parent', ['code' => 'before']);
                $deadlock = $this->failureOf(fn(): mixed => $nested ? $c->transactional($lose) : $lose($c));
                self::assertFalse($c->isTransactionActive());
                $c->insert('kc_parent', ['code' => 'after']);
            });
        });

        self::assertInstanceOf(TransactionException::class, $failure);
        self::assertSame(6060, $failure->getCode());
        self::assertSame($deadlock, $failure->getPrevious());
        self::assertSame(6035, $failure->getPrevious()?->getCode());
        $this->assertNoTransaction();
        self::assertSame(['one', 'two'], $this->storedCodes());
    }

    /** @return iterable<string, array{bool, string, \Closure(Result): mixed}> whether PDO buffers the rows, the statement, and what is read of it */
    public static function deadlocksThatNobodyRead(): iterable
    {
        $rows = 'SELECT id FROM kc_parent ORDER BY id FOR UPDATE';

        yield 'after the first row of an unbuffered result' => [false, $rows, static fn(Result $r): mixed => $r->fetchOne()];
        yield 'in an unbuffered result that is released' => [false, $rows, static function (Result $r): void {
            $r->free();
        }];
        yield 'after the first result of a procedure' => [true, 'CALL kc_read_then_write()', static fn(Result $r): array => $r->fetchAllNumeric()];
    }

    /**
     * PDO drops a failure that comes after the last row somebody read, so nobody knows that the transaction is gone.
     *
     * @param \Closure(Result): mixed $read
     */
    #[DataProvider('deadlocksThatNobodyRead')]
    #[Group('fail-closed')]
    #[Test]
    public function nothingFollowsADeadlockThatNobodyRead(bool $buffered, string $sql, \Closure $read): void
    {
        $this->createRows();
        $this->connection->executeStatement('CREATE PROCEDURE kc_read_then_write() BEGIN SELECT 1; UPDATE kc_parent SET note = NULL WHERE id = 2; END');
        $this->connection = $buffered ? $this->connection : self::unbuffered();
        $operation = static function (DefaultConnection $c) use ($sql, $read): void {
            $c->insert('kc_parent', ['code' => 'before']);
            self::meetTheRival($c);
            $read($c->executeQuery($sql));
        };

        $write = $this->failureOf(fn(): mixed => $this->connection->transactional(static function (DefaultConnection $c) use ($operation): void {
            $operation($c);
            $c->insert('kc_parent', ['code' => 'after']);
        }));
        $commit = $this->failureOf(fn(): mixed => $this->connection->transactional($operation));

        self::assertSame([6060, 6060], [$write?->getCode(), $commit?->getCode()]);
        $this->assertNoTransaction();
        self::assertSame(['one', 'two'], $this->storedCodes());
    }

    #[Group('fail-closed')]
    #[Test]
    public function byHandTheUsualRollBackFollowsADeadlock(): void
    {
        $this->createRows();

        $this->connection->beginTransaction();
        $this->connection->insert('kc_parent', ['code' => 'before']);
        self::assertSame(6035, $this->failureOf(fn(): int => $this->loseADeadlock($this->connection))?->getCode());
        self::assertSame(6060, $this->failureOf(fn(): int => $this->connection->insert('kc_parent', ['code' => 'after']))?->getCode());
        $this->connection->rollBack();
        $this->assertNoTransaction();

        $this->connection->beginTransaction();
        $this->connection->insert('kc_parent', ['code' => 'repeated']);
        $this->connection->commit();

        self::assertSame(['one', 'repeated', 'two'], $this->storedCodes());
    }

    /** @return iterable<string, array{string, ?int, bool}> */
    public static function definitionsThatCommit(): iterable
    {
        foreach (['created' => ['CREATE TABLE kc_types (id INT)', null], 'refused' => ['CREATE TABLE kc_parent (id INT)', 6030]] as $name => [$sql, $code]) {
            yield "{$name}, in the outer transaction" => [$sql, $code, false];
            yield "{$name}, in a nested one" => [$sql, $code, true];
        }
    }

    /** The server commits before DDL, whether it works or not: what came before stays, and nothing follows it. */
    #[DataProvider('definitionsThatCommit')]
    #[Group('fail-closed')]
    #[Test]
    public function nothingRunsAfterADefinitionThatCommitted(string $sql, ?int $code, bool $nested): void
    {
        $this->createRows();
        $definition = null;

        $failure = $this->failureOf(function () use ($sql, $nested, &$definition): void {
            $this->connection->transactional(function (DefaultConnection $c) use ($sql, $nested, &$definition): void {
                $c->insert('kc_parent', ['code' => 'before']);
                $definition = $this->failureOf(static fn(): mixed => $nested ? $c->transactional(static fn(DefaultConnection $c): int => $c->executeStatement($sql)) : $c->executeStatement($sql));
                self::assertFalse($c->isTransactionActive());
                $c->insert('kc_parent', ['code' => 'after']);
            });
        });

        // In a nested transaction that created the table, its own commit is what fails.
        self::assertSame($code ?? ($nested ? 6060 : null), $definition?->getCode());
        self::assertSame(6060, $failure?->getCode());
        $this->assertNoTransaction();
        self::assertSame(['before', 'one', 'two'], $this->storedCodes());

        $this->connection->transactional(static fn(DefaultConnection $c): int => $c->insert('kc_parent', ['code' => 'later']));
        self::assertSame(['before', 'later', 'one', 'two'], $this->storedCodes());
    }

    #[\Override]
    protected function endSession(DefaultConnection $connection, DefaultConnection $by): void
    {
        $by->executeStatement('KILL ' . ScalarValue::asInt($connection->executeQuery('SELECT CONNECTION_ID()')->fetchOne(), 'integer'));
    }

    #[\Override]
    protected function keepIdleForTooLong(DefaultConnection $connection): void
    {
        $connection->executeStatement('SET SESSION wait_timeout = 1');
        usleep(2_300_000); // the server counts whole seconds
    }

    private function createRows(): void
    {
        $this->connection->executeStatement('DROP PROCEDURE IF EXISTS kc_read_then_write');
        $this->createTables();
        $this->connection->insert('kc_parent', ['id' => 1, 'code' => 'one']);
        $this->connection->insert('kc_parent', ['id' => 2, 'code' => 'two']);
    }

    /** @return iterable<string, array{string, string, string|bool|null}> the expression, the type that reads it, and what it reads */
    public static function whatTheServerWrites(): iterable
    {
        yield 'date' => ["DATE '2026-11-27'", 'date', '2026-11-27 00:00:00.000000'];
        yield 'datetime' => ["CAST('2026-11-27 10:11:12.5' AS DATETIME(6))", 'datetime', '2026-11-27 10:11:12.500000'];
        yield 'instant' => ["CAST('2026-11-27 10:11:12.5' AS DATETIME(6))", 'datetimetz', '2026-11-27 10:11:12.500000'];
        yield 'time' => ["CAST('10:11:12.5' AS TIME(6))", 'time', '1970-01-01 10:11:12.500000'];
        yield 'a negative duration' => ["TIME '-01:02:03'", 'time', null];
        yield 'a duration above a day' => ["TIME '838:59:59'", 'time', null];
        yield 'an unsigned integer' => ['CAST(18446744073709551615 AS UNSIGNED)', 'bigint', '18446744073709551615'];
        yield 'a decimal' => ['CAST(1.5 AS DECIMAL(10, 4))', 'decimal', '1.5000'];
        yield 'boolean' => ['2', 'boolean', true];
    }

    #[DataProvider('whatTheServerWrites')]
    #[Test]
    public function eachTypeReadsWhatTheServerWrites(string $expression, string $type, string|bool|null $expected): void
    {
        self::assertRead($expected, $this->connection, $expression, $type);
    }

    /** Without NO_ZERO_DATE the server stores them; they are no date, and the string type reads them. */
    #[Group('fail-closed')]
    #[Test]
    public function aZeroDateIsNoDate(): void
    {
        $this->connection->executeStatement("SET SESSION sql_mode = ''");
        $this->connection->executeStatement('CREATE TEMPORARY TABLE kc_zero (d DATE, m DATE, t DATETIME, b BIT(1))');
        $this->connection->executeStatement("INSERT INTO kc_zero VALUES ('0000-00-00', '2026-11-00', '0000-00-00 00:00:00', b'0')");

        self::assertRead(null, $this->connection, 'd FROM kc_zero', 'date');
        self::assertRead(null, $this->connection, 'm FROM kc_zero', 'date');
        self::assertRead(null, $this->connection, 't FROM kc_zero', 'datetime');
        self::assertRead(null, $this->connection, 't FROM kc_zero', 'datetimetz');
        self::assertRead('0000-00-00', $this->connection, 'd FROM kc_zero', 'string');
        self::assertRead(false, $this->connection, 'b FROM kc_zero', 'boolean');
    }

    /** Holds row 1 and asks for row 2, while the other session does the opposite. */
    private function loseADeadlock(DefaultConnection $connection): int
    {
        self::meetTheRival($connection);

        return $connection->executeStatement("UPDATE kc_parent SET note = 'test' WHERE id = 2");
    }

    /** The server answers the query and then finds row 2 locked: only who reads the rows meets the deadlock. */
    private function loseADeadlockAmongTheRows(DefaultConnection $connection): int
    {
        self::meetTheRival($connection);
        $rows = $connection->executeQuery('SELECT id FROM kc_parent ORDER BY id FOR UPDATE');

        return count($rows->fetchFirstColumn());
    }

    private static function meetTheRival(DefaultConnection $connection): void
    {
        $connection->executeStatement("UPDATE kc_parent SET note = 'test' WHERE id = 1");
        $rival = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/Fixture/deadlock-rival.php'], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($rival);
        self::assertSame("ready\n", fgets($pipes[1]));
    }

    /** PDO leaves the rows of a result on the server until they are read. */
    private static function unbuffered(): DefaultConnection
    {
        return self::connect(self::params(driverOptions: [\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => false]));
    }

    #[\Override]
    protected function defaultUpdateAction(): ReferentialAction
    {
        return $this->connection->platform->version->isMariaDb() ? ReferentialAction::Restrict : ReferentialAction::NoAction;
    }

    #[\Override]
    protected function assertExplicitSchemaIsRead(SchemaInspector $inspector): void
    {
        self::assertTrue($inspector->tableExists('TABLES', 'information_schema'));
        self::assertFalse($inspector->tableExists('TABLES'));
        self::assertSame([], $inspector->listTableNames('information_schema'), 'information_schema holds views, not base tables');
        self::assertContains('TABLE_NAME', array_map(static fn(ColumnMetadata $c): string => $c->name, $inspector->listTableColumns('TABLES', 'information_schema')));
    }

    #[\Override]
    protected static function urlVariable(): string
    {
        return 'KARIRICODE_DATABASE_MYSQL_URL';
    }

    #[\Override]
    protected function autoIncrementKey(): string
    {
        return 'id INT AUTO_INCREMENT PRIMARY KEY';
    }

    #[\Override]
    protected function unknownDatabaseCode(): int
    {
        return 6012;
    }

    #[\Override]
    protected function sessionAndSchema(DefaultConnection $connection): array
    {
        return $connection->executeQuery('SELECT CONNECTION_ID(), DATABASE()')->fetchNumeric() ?: [];
    }

    #[\Override]
    protected function switchTo(string $schema): string
    {
        return "USE {$schema}";
    }

    #[\Override]
    protected function sessionIsolation(): string
    {
        $variable = $this->connection->platform->version->isMariaDb() ? '@@SESSION.tx_isolation' : '@@SESSION.transaction_isolation';

        return ScalarValue::asString($this->connection->executeQuery("SELECT {$variable}")->fetchOne(), 'string');
    }

    #[\Override]
    protected function sequenceFor(string $table): ?string
    {
        return null;
    }

    #[\Override]
    protected function inspector(): SchemaInspector
    {
        return new MySqlSchemaInspector($this->connection);
    }
}
