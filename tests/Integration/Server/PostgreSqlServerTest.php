<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Server;

use KaririCode\Database\Contract\SchemaInspector;
use KaririCode\Database\Core\Cache\CacheProfile;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\Core\Connection\DefaultConnection;
use KaririCode\Database\Core\Driver\PdoPgSqlDriver;
use KaririCode\Database\Core\Middleware\TenancyMiddleware;
use KaririCode\Database\Core\Platform\PostgreSqlPlatform;
use KaririCode\Database\Core\Schema\PostgreSqlSchemaInspector;
use KaririCode\Database\Core\Type\ScalarValue;
use KaririCode\Database\Core\Type\TypeRegistry;
use KaririCode\Database\Enum\ReferentialAction;
use KaririCode\Database\Enum\TransactionIsolationLevel;
use KaririCode\Database\Exception\QueryException;
use KaririCode\Database\Exception\TransactionException;
use KaririCode\Database\Tests\Support\ArrayCache;
use KaririCode\Database\ValueObject\ColumnMetadata;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/** Runs when KARIRICODE_DATABASE_PGSQL_URL holds a DSN such as pgsql://user:pw@127.0.0.1:5432/db. */
final class PostgreSqlServerTest extends ServerTestCase
{
    #[Test]
    public function connectsWithTheDefaultCharset(): void
    {
        self::assertInstanceOf(PostgreSqlPlatform::class, $this->connection->platform);
        self::assertTrue($this->connection->platform->version->isPostgreSql());
        self::assertSame('UTF8', $this->connection->executeQuery('SHOW client_encoding')->fetchOne(), 'utf8mb4 is sent as UTF8');
    }

    #[Test]
    public function tenancySetsTheSearchPathOnConnect(): void
    {
        $this->connection->executeStatement('DROP SCHEMA IF EXISTS "kc_tenant_a" CASCADE');
        $this->connection->executeStatement('CREATE SCHEMA "kc_tenant_a"');
        $this->connection->executeStatement('CREATE TABLE "kc_tenant_a".kc_marker (tenant VARCHAR(10))');
        $this->connection->executeStatement("INSERT INTO \"kc_tenant_a\".kc_marker VALUES ('a')");

        $tenant = (new ConnectionFactory([new TenancyMiddleware(static fn(): string => 'kc_tenant_a')]))->createConnection(self::params());

        self::assertSame('a', $tenant->executeQuery('SELECT tenant FROM kc_marker')->fetchOne());
        self::assertTrue((new PostgreSqlSchemaInspector($tenant))->tableExists('kc_marker'), 'the inspector reads the search path, not public');
        self::assertFalse((new PostgreSqlSchemaInspector($this->connection))->tableExists('kc_marker'));
        $this->connection->executeStatement('DROP SCHEMA "kc_tenant_a" CASCADE');
    }

    #[Test]
    public function anAliasNamesTheTableOfADelete(): void
    {
        $this->createCodes('a', 'b');

        $deleted = $this->connection->createQueryBuilder()->delete('kc_types', 'x')->where("x.code = 'a'")->executeStatement();

        self::assertSame([1, ['b']], [$deleted, $this->codes()]);
    }

    #[Test]
    public function anIndexLeavesOutWhatItOnlyStoresAndKeepsThePlaceOfAnExpression(): void
    {
        $this->connection->executeStatement('CREATE TABLE kc_types (id INT NOT NULL, email TEXT NOT NULL, tenant INT NOT NULL)');
        $this->connection->executeStatement('CREATE UNIQUE INDEX kc_covering ON kc_types (tenant) INCLUDE (email, id)');
        $this->connection->executeStatement('CREATE INDEX kc_expression ON kc_types (lower(email))');
        $this->connection->executeStatement('CREATE UNIQUE INDEX kc_mixed ON kc_types (tenant, lower(email), id) INCLUDE (email)');

        $this->connection->executeStatement("CREATE UNIQUE INDEX kc_live ON kc_types (email) WHERE tenant > 0 AND email <> 'x'");

        self::assertSame(['kc_covering' => ['tenant'], 'kc_expression' => [''], 'kc_live' => ['email'], 'kc_mixed' => ['tenant', '', 'id']], $this->indexColumns('kc_types'));

        $indexes = array_column((new PostgreSqlSchemaInspector($this->connection))->listTableIndexes('kc_types'), null, 'name');
        self::assertSame([['email', 'id'], [], ['email']], [$indexes['kc_covering']->included, $indexes['kc_expression']->included, $indexes['kc_mixed']->included]);
        self::assertSame([[], [0 => 'lower(email)'], [1 => 'lower(email)']], [$indexes['kc_covering']->expressions, $indexes['kc_expression']->expressions, $indexes['kc_mixed']->expressions]);
        self::assertSame([null, "((tenant > 0) AND (email <> 'x'::text))"], [$indexes['kc_mixed']->condition, $indexes['kc_live']->condition]);
    }

    #[Test]
    #[TestWith([63, 'x'])]
    #[TestWith([31, 'é'], 'characters of two bytes')]
    public function aTenantWithTheLongestNameGetsItsSchema(int $times, string $character): void
    {
        self::assertSame('63', $this->connection->executeQuery('SHOW max_identifier_length')->fetchOne(), 'a server that is built with another limit is not covered');
        $name = str_repeat($character, $times);
        $this->connection->executeStatement("DROP SCHEMA IF EXISTS \"{$name}\" CASCADE");
        $this->connection->executeStatement("CREATE SCHEMA \"{$name}\"");

        $tenant = (new ConnectionFactory([new TenancyMiddleware(static fn(): string => $name)]))->createConnection(self::params());

        self::assertSame($name, $this->sessionAndSchema($tenant)[1]);
        self::assertSame([], (new PostgreSqlSchemaInspector($this->connection))->listTableNames($name));
        $this->connection->executeStatement("DROP SCHEMA \"{$name}\"");
    }

    /** @return iterable<string, array{string, string}> the name, and the charset of the session */
    public static function namesThatTheServerReplaces(): iterable
    {
        yield '64 bytes' => [str_repeat('x', 64), 'utf8mb4'];
        yield '32 characters of two bytes' => [str_repeat('é', 32), 'utf8mb4'];
        yield '32 characters that are 64 bytes on the server' => [str_repeat("\xE9", 32), 'LATIN1'];
        yield 'the name of the account' => ['$user', 'utf8mb4'];
    }

    /** The server would take the schema of another name without an error, so it is not asked. */
    #[DataProvider('namesThatTheServerReplaces')]
    #[Group('fail-closed')]
    #[Test]
    public function aNameThatTheServerWouldReplaceLeavesEachSessionInItsSchema(string $name, string $charset): void
    {
        $this->connection->executeStatement('DROP SCHEMA IF EXISTS kc_tenant_a CASCADE');
        $this->connection->executeStatement('CREATE SCHEMA kc_tenant_a');

        foreach ([false, true] as $persistent) {
            $tenant = 'kc_tenant_a';
            $factory = new ConnectionFactory([new TenancyMiddleware(static function () use (&$tenant): string {
                return $tenant;
            })]);
            $params = self::params(persistent: $persistent, charset: $charset);
            $open = $factory->createConnection($params);
            $before = $this->sessionAndSchema($open);
            self::assertSame('kc_tenant_a', $before[1]);

            $tenant = $name;
            self::assertSame(6013, $this->failureOf(static fn(): mixed => $factory->createConnection($params))?->getCode());
            self::assertSame($before, $this->sessionAndSchema($open));

            // A statement written by hand: the platform does not know the charset of the session.
            if ($charset === 'utf8mb4') {
                self::assertSame(6013, $this->failureOf(static fn(): mixed => $open->executeStatement($open->platform->getSetSchemaPathSql($name)))?->getCode());
                self::assertSame($before, $this->sessionAndSchema($open));
            }
        }

        $this->connection->executeStatement('DROP SCHEMA kc_tenant_a CASCADE');
    }

    /** The two sessions differ in their search path only: the SQL, the user and the store are the same, and both are open at once. */
    #[Group('fail-closed')]
    #[Test]
    #[TestWith([false], 'sessions that end with their connection')]
    #[TestWith([true], 'persistent sessions')]
    public function aCachedResultStaysWithItsTenant(bool $persistent): void
    {
        $schemas = ['kc_tenant_a', 'kc_tenant_b'];

        foreach ($schemas as $schema) {
            $this->connection->executeStatement("DROP SCHEMA IF EXISTS {$schema} CASCADE");
            $this->connection->executeStatement("CREATE SCHEMA {$schema}");
            $this->connection->executeStatement("CREATE TABLE {$schema}.kc_marker AS SELECT '{$schema}' AS tenant");
        }

        $profile = new CacheProfile(cache: new ArrayCache());
        $open = static fn(string $schema): DefaultConnection => (new ConnectionFactory([new TenancyMiddleware(static fn(): string => $schema)]))->createConnection(self::params(persistent: $persistent));
        $read = static fn(DefaultConnection $tenant): mixed => $tenant->executeCacheQuery('SELECT tenant FROM kc_marker', [], [], $profile)->fetchOne();

        self::assertSame($schemas, array_map($read, array_map($open, $schemas)));
        self::assertSame($schemas, array_map($read, array_map($open, $schemas)), 'read from the store');

        foreach ($schemas as $schema) {
            $this->connection->executeStatement("DROP SCHEMA {$schema} CASCADE");
        }
    }

    #[Test]
    public function theCharsetIsSentAsAPostgreSqlEncoding(): void
    {
        $base = self::params();
        foreach (['LATIN1' => 'LATIN1', 'UTF8MB4' => 'UTF8', 'utf8' => 'UTF8'] as $charset => $encoding) {
            $connection = self::connect(new ConnectionParams(driver: $base->driver, host: $base->host, port: $base->port, database: $base->database, username: $base->username, password: $base->password, charset: $charset));

            self::assertSame($encoding, $connection->executeQuery('SHOW client_encoding')->fetchOne(), $charset);
        }
        self::assertInstanceOf(\Pdo\Pgsql::class, $this->connection->nativeConnection());
    }

    /** @return iterable<string, array{bool}> */
    public static function depths(): iterable
    {
        yield 'in the outer transaction' => [false];
        yield 'in a nested one' => [true];
    }

    /** @return iterable<string, array{string, string, string|bool|null}> the expression, the type that reads it, and what it reads */
    public static function whatTheServerWrites(): iterable
    {
        yield 'date' => ["date '2026-11-27'", 'date', '2026-11-27 00:00:00.000000'];
        yield 'date before the era' => ["date '0044-03-15 BC'", 'date', '-0043-03-15 00:00:00.000000'];
        yield 'date after the year 9999' => ["date '12026-01-02'", 'date', '+12026-01-02 00:00:00.000000'];
        yield 'date without an end' => ["date 'infinity'", 'date', null];
        yield 'timestamp' => ["timestamp '2026-11-27 10:11:12.5'", 'datetime', '2026-11-27 10:11:12.500000'];
        yield 'instant' => ["timestamptz '2026-11-27 10:11:12.123456+00'", 'datetimetz', '2026-11-27 10:11:12.123456'];
        yield 'instant before the era' => ["timestamptz '1800-01-01 00:00:00+00 BC'", 'datetimetz', '-1799-01-01 00:00:00.000000'];
        yield 'time' => ["time '10:11:12.5'", 'time', '1970-01-01 10:11:12.500000'];
        yield 'time with an offset' => ["timetz '10:11:12+05:30'", 'time', '1970-01-01 10:11:12.000000'];
        yield 'the last time of a day' => ["time '24:00'", 'time', '1970-01-02 00:00:00.000000'];
        yield 'numeric without a value' => ["'NaN'::numeric", 'decimal', 'NaN'];
        yield 'numeric without an end' => ["'-Infinity'::numeric", 'decimal', '-Infinity'];
        yield 'a small numeric' => ['1e-20::numeric', 'decimal', '0.00000000000000000001'];
        yield 'a sum of bigint' => ['SUM(9223372036854775807::bigint)', 'bigint', '9223372036854775807'];
        yield 'boolean' => ['false', 'boolean', false];
        yield 'boolean as text' => ['false::text', 'boolean', false];
        yield 'interval' => ["interval '1 day 2 hours'", 'dateinterval', null];
    }

    #[DataProvider('whatTheServerWrites')]
    #[Test]
    public function eachTypeReadsWhatTheServerWrites(string $expression, string $type, string|bool|null $expected): void
    {
        // The timestamp fixtures below compare UTC wall times, independent of the server default.
        $this->connection->executeStatement("SET TIME ZONE 'UTC'");
        self::assertRead($expected, $this->connection, $expression, $type);
    }

    #[TestWith(['1 year 2 months 3 days 4 hours 5 minutes 6 seconds', '1 year 2 mons 3 days 04:05:06'])]
    #[TestWith(['1 month -2 days -3 hours', '1 mon -2 days -03:00:00'])]
    #[TestWith(['-1 day', '-1 days'])]
    #[Test]
    public function theTextOfAnIntervalIsOneForTheServerToo(string $relative, string $expected): void
    {
        $text = (new TypeRegistry())->get('dateinterval')->convertToDatabaseValue(\DateInterval::createFromDateString($relative), $this->connection->platform);

        self::assertSame($expected, $this->connection->executeQuery('SELECT CAST(? AS interval)', [$text])->fetchOne());
    }

    #[Test]
    public function anInstantInTheLocalTimeOfAPlaceIsRead(): void
    {
        $this->connection->executeStatement("SET TIME ZONE 'America/Sao_Paulo'");
        $read = (new TypeRegistry())->get('datetimetz')->convertToPhpValue($this->connection->executeQuery("SELECT timestamptz '1800-01-01 00:00:00+00'")->fetchOne(), $this->connection->platform);

        self::assertInstanceOf(\DateTimeImmutable::class, $read);
        self::assertSame(-5364662400, $read->getTimestamp(), 'an offset with seconds, -03:06:28');
    }

    /** A deferred key is checked by COMMIT, which then rolls back. */
    #[DataProvider('depths')]
    #[Group('fail-closed')]
    #[Test]
    public function aRefusedCommitStoresNothingAndLeavesNoTransaction(bool $nested): void
    {
        $this->createDeferredKey();
        $orphan = static fn(DefaultConnection $c): int => $c->insert('kc_child', ['parent_id' => 999]);

        $failure = $this->failureOf(fn(): mixed => $this->connection->transactional($nested ? static fn(DefaultConnection $c): mixed => $c->transactional($orphan) : $orphan));

        self::assertInstanceOf(QueryException::class, $failure);
        self::assertSame(6033, $failure->getCode());
        $this->assertNoTransaction();
        self::assertSame(0, $this->connection->executeQuery('SELECT COUNT(*) FROM kc_child')->fetchOne());

        $this->connection->transactional(static fn(DefaultConnection $c): int => $c->insert('kc_parent', ['code' => 'next']));
        self::assertSame(['next'], $this->storedCodes());
    }

    #[Group('fail-closed')]
    #[Test]
    public function aRefusedCommitIsAnExceptionWhenPdoIsSilent(): void
    {
        $this->createDeferredKey();
        $silent = self::connect(self::params(driverOptions: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]));

        $failure = $this->failureOf(static fn(): mixed => $silent->transactional(static fn(DefaultConnection $c): int => $c->insert('kc_child', ['parent_id' => 999])));

        self::assertSame(6039, $failure?->getCode());
        self::assertSame(0, $silent->transactionNestingLevel());
    }

    #[Group('fail-closed')]
    #[Test]
    public function aRefusedCharsetOpensNoSessionWhenPdoIsSilent(): void
    {
        $params = self::params(driverOptions: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
        $refused = new ConnectionParams(driver: $params->driver, host: $params->host, port: $params->port, database: $params->database, username: $params->username, password: $params->password, charset: 'no-such-charset', driverOptions: $params->driverOptions);

        self::assertSame(6010, $this->failureOf(static fn() => self::connect($refused))?->getCode());
    }

    #[Group('fail-closed')]
    #[Test]
    public function byHandTheUsualRollBackFollowsARefusedCommit(): void
    {
        $this->createDeferredKey();

        $failure = $this->failureOf(function (): void {
            $this->connection->beginTransaction();

            try {
                $this->connection->insert('kc_child', ['parent_id' => 999]);
                $this->connection->commit();
            } catch (\Throwable $e) {
                $this->connection->rollBack();

                throw $e;
            }
        });

        self::assertSame(6033, $failure?->getCode(), 'rollBack() did not replace it');
        $this->assertNoTransaction();
        self::assertSame(1, $this->connection->insert('kc_parent', ['code' => 'next']));
    }

    /** @return iterable<string, array{int, \Closure(DefaultConnection): mixed}> what fails in a transaction, and its code */
    public static function errorsThatLoseTheTransaction(): iterable
    {
        yield 'a statement' => [6032, static fn(DefaultConnection $c): int => $c->insert('kc_parent', ['id' => 1, 'code' => 'a'])];
        yield 'the last id, without a sequence' => [6039, static fn(DefaultConnection $c): string => $c->lastInsertId()];
        yield 'the last id of an unknown sequence' => [6030, static fn(DefaultConnection $c): string => $c->lastInsertId('kc_no_sequence')];
    }

    /**
     * After an error PostgreSQL answers COMMIT with a rollback and no error.
     *
     * @param \Closure(DefaultConnection): mixed $error
     */
    #[DataProvider('errorsThatLoseTheTransaction')]
    #[Group('fail-closed')]
    #[Test]
    public function aCallbackThatHidesAnErrorIsNotReportedAsCommitted(int $code, \Closure $error): void
    {
        $this->createTables();

        $failure = $this->failureOf(fn(): mixed => $this->connection->transactional(function (DefaultConnection $c) use ($code, $error): string {
            $c->insert('kc_parent', ['id' => 1, 'code' => 'a']);
            self::assertSame($code, $this->failureOf(static fn(): mixed => $error($c))?->getCode());

            return 'done';
        }));

        self::assertInstanceOf(TransactionException::class, $failure);
        self::assertSame([6062, $code], [$failure->getCode(), $failure->getPrevious()?->getCode()]);
        $this->assertNoTransaction();
        self::assertSame([], $this->storedCodes());
    }

    /** @param \Closure(DefaultConnection): mixed $error */
    #[DataProvider('errorsThatLoseTheTransaction')]
    #[Group('fail-closed')]
    #[Test]
    public function byHandACommitAfterAHiddenErrorIsRefused(int $code, \Closure $error): void
    {
        $this->createTables();

        $this->connection->beginTransaction();
        $this->connection->insert('kc_parent', ['id' => 1, 'code' => 'a']);
        self::assertSame($code, $this->failureOf(fn(): mixed => $error($this->connection))?->getCode());

        self::assertSame(6062, $this->failureOf(fn() => $this->connection->commit())?->getCode());
        $this->assertNoTransaction();
        self::assertSame([], $this->storedCodes());
    }

    /** PHP 8.5 can leave the rows on the server until they are read, and the error with them; PHP 8.4 reads them all at once. */
    #[Group('fail-closed')]
    #[Test]
    public function anErrorAmongTheRowsIsNotReportedAsCommitted(): void
    {
        $this->createTables();
        $late = self::connect(self::params(driverOptions: [\PDO::ATTR_PREFETCH => 0]));

        $failure = $this->failureOf(fn(): mixed => $late->transactional(function (DefaultConnection $c): void {
            $c->insert('kc_parent', ['code' => 'lost']);
            $read = static fn(): array => $c->executeQuery('SELECT 1 / (3 - n) FROM generate_series(1, 9) n')->fetchFirstColumn();
            self::assertSame(6039, $this->failureOf($read)?->getCode());
        }));

        self::assertInstanceOf(TransactionException::class, $failure);
        self::assertSame([6062, 6039], [$failure->getCode(), $failure->getPrevious()?->getCode()]);
        self::assertSame([], $this->storedCodes());
    }

    /** @return iterable<string, array{\Closure(DefaultConnection): mixed}> errors that take nothing with them */
    public static function errorsThatLoseNothing(): iterable
    {
        yield 'in a nested transaction' => [static fn(DefaultConnection $c): mixed => $c->transactional(static fn(DefaultConnection $c): int => $c->insert('kc_parent', ['code' => 'a']))];
        yield 'after a savepoint' => [static function (DefaultConnection $c): void {
            $c->createSavepoint('own');

            try {
                $c->insert('kc_parent', ['code' => 'a']);
            } finally {
                $c->rollBackSavepoint('own');
            }
        }];
        yield 'before the server saw the statement' => [static fn(DefaultConnection $c): mixed => $c->executeQuery('SELECT :a', ['b' => 1])];
    }

    /** @param \Closure(DefaultConnection): mixed $error */
    #[DataProvider('errorsThatLoseNothing')]
    #[Test]
    public function aCallbackMayGoOnAfterAnErrorThatLosesNothing(\Closure $error): void
    {
        $this->createTables();
        $this->connection->transactional(function (DefaultConnection $c) use ($error): void {
            $c->insert('kc_parent', ['code' => 'a']);
            self::assertInstanceOf(QueryException::class, $this->failureOf(static fn(): mixed => $error($c)));
        });

        self::assertSame(['a'], $this->storedCodes());
    }

    /** The usual "insert unless it exists": the transaction holds nothing that the error could undo. */
    #[Test]
    public function anErrorOfTheOnlyStatementLosesNothing(): void
    {
        $this->createTables();
        $this->connection->insert('kc_parent', ['code' => 'a']);

        self::assertSame('exists', $this->connection->transactional(function (DefaultConnection $c): string {
            return $this->failureOf(static fn(): int => $c->insert('kc_parent', ['code' => 'a'])) === null ? 'new' : 'exists';
        }));
        self::assertSame(['a'], $this->storedCodes());
    }

    /** Why the contract asks for it outside a transaction: the server undoes the level, and nothing tells the connection. */
    #[Test]
    public function aLevelSetInATransactionEndsWithItsRollBack(): void
    {
        $before = $this->sessionIsolation();
        $this->connection->beginTransaction();
        $this->connection->setTransactionIsolation(TransactionIsolationLevel::Serializable);
        $this->connection->rollBack();

        self::assertSame($before, $this->sessionIsolation());
        self::assertSame(TransactionIsolationLevel::Serializable, $this->connection->transactionIsolation());
    }

    #[\Override]
    protected function keepIdleForTooLong(DefaultConnection $connection): void
    {
        $connection->executeStatement("SET idle_in_transaction_session_timeout = '100ms'");
        usleep(400_000);
    }

    #[\Override]
    protected function endSession(DefaultConnection $connection, DefaultConnection $by): void
    {
        $by->executeQuery('SELECT pg_terminate_backend(?)', [$connection->executeQuery('SELECT pg_backend_pid()')->fetchOne()]);
        usleep(100_000); // the signal is delivered after the answer
    }

    private function createDeferredKey(): void
    {
        $this->createTables();
        $this->connection->executeStatement('ALTER TABLE kc_child ALTER CONSTRAINT kc_child_fk DEFERRABLE INITIALLY DEFERRED');
    }

    #[\Override]
    protected function defaultUpdateAction(): ReferentialAction
    {
        return ReferentialAction::NoAction;
    }

    #[\Override]
    protected function assertExplicitSchemaIsRead(SchemaInspector $inspector): void
    {
        $this->connection->executeStatement('DROP SCHEMA IF EXISTS kc_other CASCADE');
        $this->connection->executeStatement('CREATE SCHEMA kc_other');
        $this->connection->executeStatement('CREATE TABLE kc_other.kc_elsewhere (id INT PRIMARY KEY, parent_id INT REFERENCES kc_other.kc_elsewhere (id))');

        try {
            self::assertFalse($inspector->tableExists('kc_elsewhere'));
            self::assertTrue($inspector->tableExists('kc_elsewhere', 'kc_other'));
            self::assertSame(['kc_elsewhere'], $inspector->listTableNames('kc_other'));
            self::assertSame(['id', 'parent_id'], array_map(static fn(ColumnMetadata $c): string => $c->name, $inspector->listTableColumns('kc_elsewhere', 'kc_other')));
            self::assertCount(1, $inspector->listTableIndexes('kc_elsewhere', 'kc_other'));
            self::assertCount(1, $inspector->listTableForeignKeys('kc_elsewhere', 'kc_other'));
            self::assertSame([], $inspector->listTableColumns('kc_elsewhere'));
        } finally {
            $this->connection->executeStatement('DROP SCHEMA kc_other CASCADE');
        }
    }

    #[\Override]
    protected static function urlVariable(): string
    {
        return 'KARIRICODE_DATABASE_PGSQL_URL';
    }

    #[\Override]
    protected function autoIncrementKey(): string
    {
        return 'id SERIAL PRIMARY KEY';
    }

    #[\Override]
    protected function unknownDatabaseCode(): int
    {
        return 6013;
    }

    #[\Override]
    protected function sessionAndSchema(DefaultConnection $connection): array
    {
        return $connection->executeQuery('SELECT pg_backend_pid(), current_schema()')->fetchNumeric() ?: [];
    }

    #[\Override]
    protected function switchTo(string $schema): string
    {
        return "SET search_path TO {$schema}";
    }

    #[\Override]
    protected function sessionIsolation(): string
    {
        return ScalarValue::asString($this->connection->executeQuery('SHOW default_transaction_isolation')->fetchOne(), 'string');
    }

    #[\Override]
    protected function sequenceFor(string $table): string
    {
        return "{$table}_id_seq";
    }

    #[\Override]
    protected function inspector(): SchemaInspector
    {
        return new PostgreSqlSchemaInspector($this->connection);
    }
}
