<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\Core\Connection\DefaultConnection;
use KaririCode\Database\Core\Driver\ExceptionConverter\AbstractExceptionConverter;
use KaririCode\Database\Core\Driver\ExceptionConverter\SqliteExceptionConverter;
use KaririCode\Database\Core\Driver\Pdo\PdoConnection;
use KaririCode\Database\Core\Driver\Pdo\PdoResult;
use KaririCode\Database\Core\Driver\Pdo\PdoStatement;
use KaririCode\Database\Core\Driver\PdoSqliteDriver;
use KaririCode\Database\Exception\ConnectionException;
use KaririCode\Database\Exception\DatabaseException;
use KaririCode\Database\Exception\QueryException;
use KaririCode\Database\Tests\Support\Sqlite;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * ADR-004: no layer above the driver sees a raw PDOException. Each error
 * path of the PDO wrappers (prepare, exec, execute, fetch, transactions,
 * connect) arrives as a package exception with the driver error kept as
 * its cause.
 */
#[CoversClass(PdoConnection::class)]
#[CoversClass(PdoStatement::class)]
#[CoversClass(PdoResult::class)]
#[CoversClass(PdoSqliteDriver::class)]
#[CoversClass(SqliteExceptionConverter::class)]
#[CoversClass(AbstractExceptionConverter::class)]
final class ErrorConversionTest extends TestCase
{
    #[Test]
    public function statementErrorsArriveAsPackageExceptions(): void
    {
        $connection = Sqlite::connection();
        $connection->executeStatement('CREATE TABLE parent (id INTEGER PRIMARY KEY, code TEXT NOT NULL UNIQUE)');
        $connection->executeStatement('CREATE TABLE child (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL REFERENCES parent (id))');
        $connection->insert('parent', ['id' => 1, 'code' => 'a']);

        self::assertConverted(6039, static fn(): mixed => $connection->executeQuery('SELEC 1'));
        self::assertConverted(6039, static fn(): int => $connection->executeStatement('DELETE FROM missing_table'));
        self::assertConverted(6032, static fn(): int => $connection->insert('parent', ['id' => 2, 'code' => 'a']));
        self::assertConverted(6032, static fn(): int => $connection->executeStatement("INSERT INTO parent (id, code) VALUES (3, 'a')"));
        self::assertConverted(6034, static fn(): int => $connection->executeStatement('INSERT INTO parent (id, code) VALUES (4, NULL)'));
        self::assertConverted(6033, static fn(): int => $connection->insert('child', ['parent_id' => 99]));
    }

    /** SQLite evaluates rows lazily: the second row fails on the second fetch, after execute() succeeded. */
    #[Test]
    public function anErrorWhileFetchingIsConverted(): void
    {
        $connection = Sqlite::connection();
        $connection->executeStatement('CREATE TABLE docs (v TEXT)');
        $connection->executeStatement("INSERT INTO docs VALUES ('{\"a\":1}'), ('not json')");
        $sql = "SELECT json_extract(v, '$.a') AS a FROM docs ORDER BY rowid";

        self::assertConverted(6039, static fn(): array => $connection->executeQuery($sql)->fetchAllAssociative());
        try {
            $connection->executeQuery($sql)->fetchAllAssociative();
        } catch (QueryException $e) {
            // PHP 8.4 leaves the text in errorInfo(), and PHP 8.5 throws it.
            self::assertMatchesRegularExpression('/\ASQLSTATE\[HY000\]: (General error: 1 )?malformed JSON\z/', $e->getPrevious()?->getMessage() ?? '', 'the cause carries the text of the driver');
        }
        self::assertConverted(6039, static fn(): array => $connection->executeQuery($sql)->fetchAllNumeric());
        self::assertConverted(6039, static fn(): array => $connection->executeQuery($sql)->fetchFirstColumn());
        self::assertConverted(6039, static fn(): array => iterator_to_array($connection->executeQuery($sql)->iterateAssociative()));
        self::assertConverted(6039, static fn(): array => iterator_to_array($connection->executeQuery($sql)->iterateNumeric()));

        $result = $connection->executeQuery($sql);
        self::assertSame(1, $result->fetchOne());
        self::assertConverted(6039, static fn(): mixed => $result->fetchOne());
    }

    #[Test]
    public function ABusyDatabaseIsALockTimeout(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'kcdb');
        self::assertIsString($file);

        try {
            $writer = (new PdoSqliteDriver())->connect(new ConnectionParams(driver: 'pdo_sqlite', database: $file));
            $writer->exec('CREATE TABLE t (v INTEGER)');
            $writer->exec('BEGIN IMMEDIATE');
            $writer->exec('INSERT INTO t VALUES (1)');
            $blocked = (new PdoSqliteDriver())->connect(new ConnectionParams(driver: 'pdo_sqlite', database: $file, driverOptions: [\PDO::ATTR_TIMEOUT => 0]));

            self::assertConverted(6036, static fn(): int => $blocked->exec('INSERT INTO t VALUES (2)'));
            $writer->exec('ROLLBACK');
        } finally {
            foreach ([$file, "{$file}-wal", "{$file}-shm"] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function transactionCallsOnTheDriverAreConverted(): void
    {
        $driverConnection = (new PdoSqliteDriver())->connect(new ConnectionParams(driver: 'pdo_sqlite'));

        self::assertConverted(6039, static fn() => $driverConnection->commit());
        self::assertConverted(6039, static fn() => $driverConnection->rollBack());
        $driverConnection->beginTransaction();
        self::assertConverted(6039, static fn() => $driverConnection->beginTransaction());
        $driverConnection->rollBack();
    }

    #[Test]
    #[Group('fail-closed')]
    public function AFileThatCannotBeOpenedIsAConnectionFailure(): void
    {
        try {
            (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite', database: '/kc-missing-directory/app.db'));
            self::fail('the database opened');
        } catch (ConnectionException $e) {
            self::assertSame(6010, $e->getCode());
            self::assertInstanceOf(\PDOException::class, $e->getPrevious());
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function pdoErrorModeSilentStillFails(): void
    {
        $driverConnection = (new PdoSqliteDriver())->connect(new ConnectionParams(driver: 'pdo_sqlite', driverOptions: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]));

        self::assertConverted(6038, static fn() => $driverConnection->prepare('SELEC 1'));
        self::assertConverted(6039, static fn() => $driverConnection->exec('SELEC 1'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function aFailedWriteUndoesTheWholeTransactionWhenPdoIsSilent(): void
    {
        $connection = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite', driverOptions: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]));
        $connection->executeStatement('CREATE TABLE t (id INTEGER PRIMARY KEY)');
        $connection->insert('t', ['id' => 1]);

        self::assertConverted(6039, static fn(): mixed => $connection->transactional(static function (DefaultConnection $c): void {
            $c->insert('t', ['id' => 2]);
            $c->insert('t', ['id' => 1]);
        }));
        self::assertSame([1], $connection->executeQuery('SELECT id FROM t')->fetchFirstColumn());
        self::assertConverted(6039, static fn(): mixed => $connection->executeQuery('SELECT id FROM t WHERE id = ?', [1, 2]));
    }

    #[Test]
    #[Group('fail-closed')]
    public function AValueThatPdoDoesNotBindFails(): void
    {
        $statement = $this->createMock(\PDOStatement::class);
        $statement->method('bindValue')->willReturn(false);

        self::assertConverted(6037, static fn() => (new PdoStatement($statement, new SqliteExceptionConverter()))->bindValue(1, 'x'));
    }

    /** Nothing says that keys are checked in a session whose own settings were refused. */
    #[Test]
    #[Group('fail-closed')]
    public function AFileThatIsNoDatabaseOpensNoSessionWhenPdoIsSilent(): void
    {
        self::assertConverted(6010, static fn() => (new PdoSqliteDriver())->connect(new ConnectionParams(driver: 'pdo_sqlite', database: __FILE__, driverOptions: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT])));
    }

    /** @return iterable<string, array{string}> */
    public static function transactionCalls(): iterable
    {
        yield 'begin' => ['beginTransaction'];
        yield 'commit' => ['commit'];
        yield 'rollback' => ['rollBack'];
    }

    /** @param 'beginTransaction'|'commit'|'rollBack' $call */
    #[DataProvider('transactionCalls')]
    #[Test]
    #[Group('fail-closed')]
    public function aTransactionCallThatPdoAnswersWithFalseFails(string $call): void
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method($call)->willReturn(false);

        self::assertConverted(6039, static fn() => (new PdoConnection($pdo, new SqliteExceptionConverter()))->{$call}());
    }

    /** fetchAll() may give the rows before the error and throw nothing; a driver that knows no more than the SQLSTATE gives no text. */
    #[TestWith(['malformed JSON'])]
    #[TestWith([null])]
    #[Test]
    #[Group('fail-closed')]
    public function theRowsBeforeAnErrorAreNoResult(?string $text): void
    {
        $statement = new class ($text) extends \PDOStatement {
            public string $queryString = 'SELECT id FROM orders';

            public function __construct(private readonly ?string $text) {}

            /** @return list<array{id: int}> */
            #[\Override]
            public function fetchAll(int $mode = \PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                return [['id' => 1]];
            }

            /** @return array{string, null, ?string} */
            #[\Override]
            public function errorInfo(): array
            {
                return ['HY000', null, $this->text];
            }
        };

        try {
            $rows = (new PdoResult($statement, new SqliteExceptionConverter()))->fetchAllAssociative();
            self::fail(count($rows) . ' row passed as all of them');
        } catch (QueryException $e) {
            self::assertSame([6039, 'HY000'], [$e->getCode(), $e->sqlState]);
            self::assertStringContainsString($text ?? 'HY000', $e->getPrevious()?->getMessage() ?? '', 'the cause says what the driver knows');
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function anIdThatPdoAnswersWithFalseIsNoId(): void
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('lastInsertId')->willReturn(false);

        self::assertConverted(6039, static fn(): string => (new PdoConnection($pdo, new SqliteExceptionConverter()))->lastInsertId());
    }

    private static function assertConverted(int $code, \Closure $operation): void
    {
        try {
            $operation();
            self::fail("expected the database error {$code}");
        } catch (DatabaseException $e) {
            self::assertSame($code, $e->getCode());
            if ($e->getPrevious() !== null || !in_array($code, [6010, 6037, 6038, 6039], true)) {
                self::assertInstanceOf(\PDOException::class, $e->getPrevious());
            }
            self::assertInstanceOf($code === 6010 ? ConnectionException::class : QueryException::class, $e);
        }
    }
}
