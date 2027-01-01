<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Server;

use KaririCode\Database\Core\Cache\CacheProfile;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\Core\Connection\DefaultConnection;
use KaririCode\Database\Core\Middleware\TenancyMiddleware;
use KaririCode\Database\DsnParser;
use KaririCode\Database\Enum\ReferentialAction;
use KaririCode\Database\Enum\TransactionIsolationLevel;
use KaririCode\Database\Event\TransactionBegun;
use KaririCode\Database\Event\TransactionCommitted;
use KaririCode\Database\Exception\ConfigurationException;
use KaririCode\Database\Exception\ConnectionException;
use KaririCode\Database\Exception\DatabaseException;
use KaririCode\Database\Exception\QueryException;
use KaririCode\Database\Contract\QueryBuilder;
use KaririCode\Database\Contract\SchemaInspector;
use KaririCode\Database\Tests\Support\ArrayCache;
use KaririCode\Database\Tests\Support\HostileValues;
use KaririCode\Database\Tests\Support\ScopedRows;
use KaririCode\Database\Tests\Support\TypeRoundTrip;
use KaririCode\Database\Core\Type\ScalarValue;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * The behaviour a SQLite file cannot show: credentials and unknown
 * databases refused by a server, vendor error codes, session isolation,
 * advisory locks between two sessions, the information_schema readers and
 * every built-in type in a server column. A subclass names its server
 * through an environment variable holding a DSN; without it the tests are
 * skipped.
 */
abstract class ServerTestCase extends TestCase
{
    use HostileValues;
    use ScopedRows;
    use TypeRoundTrip;

    protected DefaultConnection $connection;

    /** Environment variable that holds the DSN, e.g. pgsql://user:pw@127.0.0.1:5432/db. */
    abstract protected static function urlVariable(): string;

    /** @return array<int, mixed> the server's id of the session, and the schema or database it is in */
    abstract protected function sessionAndSchema(DefaultConnection $connection): array;

    /** The statement that moves a session to another schema or database. */
    abstract protected function switchTo(string $schema): string;

    abstract protected function autoIncrementKey(): string;

    /** Code for a database the server does not have (MySQL hides it behind 1044 for a user without global grants). */
    abstract protected function unknownDatabaseCode(): int;

    /** Isolation level of the session as the server reports it. */
    abstract protected function sessionIsolation(): string;

    abstract protected function sequenceFor(string $table): ?string;

    abstract protected function inspector(): SchemaInspector;

    /** The update action a catalog reports for a key declared without one. */
    abstract protected function defaultUpdateAction(): ReferentialAction;

    /** An explicit schema argument is read instead of the current one. */
    abstract protected function assertExplicitSchemaIsRead(SchemaInspector $inspector): void;

    /** The server closes the session of the first connection, as an administrator would. */
    abstract protected function endSession(DefaultConnection $connection, DefaultConnection $by): void;

    /** The server closes the session of the connection, which sends nothing for longer than the server waits. */
    abstract protected function keepIdleForTooLong(DefaultConnection $connection): void;

    protected function setUp(): void
    {
        $this->connection = self::connect(self::params());
        $this->dropTables();
    }

    protected function tearDown(): void
    {
        // Without a server, setUp() skips the test before it opens the connection.
        if (isset($this->connection)) {
            $this->dropTables();
        }
    }

    #[Test]
    public function wrongCredentialsAreAConfigurationError(): void
    {
        $this->expectRefusal(self::params(password: 'wrong-' . bin2hex(random_bytes(4))), 6012); // a wrong password on purpose
    }

    #[Test]
    public function anUnknownDatabaseIsAConfigurationError(): void
    {
        $this->expectRefusal(self::params(database: 'kc_missing_' . bin2hex(random_bytes(3))), $this->unknownDatabaseCode());
    }

    /** The name can come from a tenant's record: it names one database and adds no parameter to the driver's string. */
    #[Test]
    #[Group('fail-closed')]
    public function ADatabaseNameAddsNoConnectionParameter(): void
    {
        $database = self::params()->database;

        foreach (["kc_missing;dbname={$database}", "kc_missing dbname={$database}", "kc_missing' dbname='{$database}", "kc_missing\\' dbname='{$database}"] as $name) {
            try {
                self::connect(self::params(database: $name));
                self::fail("the server accepted the connection: {$name}");
            } catch (ConfigurationException $e) {
                self::assertSame($this->unknownDatabaseCode(), $e->getCode(), $name);
            }
        }
    }

    /** The servers of the suite have no certificate of that authority, and CI's have none at all (ADR-018). */
    #[Test]
    #[Group('fail-closed')]
    public function anAuthorityLeavesNoFallbackToPlainText(): void
    {
        $this->expectRefusal(self::params(tlsCaFile: __FILE__), 6010);
    }

    /** PDO finds a persistent session by the connection string and the account, which on MySQL do not say how it travels. */
    #[Group('fail-closed')]
    #[Test]
    public function anAuthorityTakesNoPersistentSessionInPlainText(): void
    {
        self::assertTrue(self::connect(self::params(persistent: true))->ping());

        $this->expectRefusal(self::params(tlsCaFile: __FILE__, persistent: true), 6010);
    }

    #[Test]
    public function integrityViolationsKeepTheirMeaning(): void
    {
        $this->createTables();
        $this->connection->insert('kc_parent', ['code' => 'a']);

        self::assertQueryError(6032, fn(): int => $this->connection->insert('kc_parent', ['code' => 'a']));
        self::assertQueryError(6032, fn(): int => $this->connection->executeStatement("INSERT INTO kc_parent (code) VALUES ('a')"));
        self::assertQueryError(6034, fn(): int => $this->connection->executeStatement('INSERT INTO kc_parent (code) VALUES (NULL)'));
        self::assertQueryError(6033, fn(): int => $this->connection->insert('kc_child', ['parent_id' => 999]));
    }

    #[Test]
    public function syntaxErrorsAndUnknownTablesAreQueryErrors(): void
    {
        self::assertQueryError(6030, fn(): mixed => $this->connection->executeQuery('SELEC 1')->fetchOne());
        self::assertQueryError(6030, fn(): mixed => $this->connection->executeQuery('SELECT * FROM kc_missing_table')->fetchOne());
    }

    /** @param list<int> $parameters */
    #[TestWith([[1]])]
    #[TestWith([[1, 2, 3]])]
    #[Test]
    public function aWrongNumberOfParametersIsAQueryError(array $parameters): void
    {
        self::assertQueryError(6037, fn(): mixed => $this->connection->executeQuery('SELECT ? AS a, ? AS b', $parameters)->fetchOne());
    }

    /** PDO gives one persistent session to every connection that looks the same to it, also while another one uses it. */
    #[Group('fail-closed')]
    #[Test]
    public function persistentSessionsOfTwoTenantsStayApart(): void
    {
        $configured = ScalarValue::asString($this->sessionAndSchema($this->connection)[1], 'string');
        $tenants = ['information_schema', $configured, null];
        $connections = array_map(self::openedFor(...), $tenants);

        $seen = array_map($this->sessionAndSchema(...), $connections);
        self::assertSame(['information_schema', $configured, $configured], array_column($seen, 1));
        self::assertCount(3, array_unique(array_column($seen, 0), SORT_REGULAR));

        $later = array_map(fn(?string $tenant): array => $this->sessionAndSchema(self::openedFor($tenant)), $tenants);
        self::assertSame($seen, $later, 'the next connection of a tenant gets its session, and leaves the others where they are');
        self::assertSame($seen, array_map($this->sessionAndSchema(...), $connections));
    }

    /** PDO hands a persistent session over as the last connection left it. */
    #[Group('fail-closed')]
    #[Test]
    public function APersistentSessionThatWasMovedGoesBackToTheConfiguration(): void
    {
        [, $configured] = $this->sessionAndSchema($this->connection);
        $moved = self::openedFor(null);
        $moved->executeStatement($this->switchTo('information_schema'));
        [$session, $schema] = $this->sessionAndSchema($moved);
        self::assertSame('information_schema', $schema);

        self::assertSame([$session, $configured], $this->sessionAndSchema(self::openedFor(null)));
    }

    /** The server says whether a transaction is open, also one that the connection did not open. */
    #[Group('fail-closed')]
    #[Test]
    #[TestWith([true], 'a transaction of the connection')]
    #[TestWith([false], 'a transaction written as SQL')]
    public function rowsReadInATransactionStayOutOfTheStore(bool $ofTheConnection): void
    {
        $this->createTables();
        $cache = new ArrayCache();
        $codes = static fn(DefaultConnection $c): array => $c->executeCacheQuery('SELECT code FROM kc_parent', [], [], new CacheProfile(ttl: 60, cache: $cache))->fetchFirstColumn();

        $ofTheConnection ? $this->connection->beginTransaction() : $this->connection->executeStatement('BEGIN');
        $this->connection->insert('kc_parent', ['code' => 'undone']);
        self::assertSame(['undone'], $codes($this->connection), 'the transaction sees its own rows');
        $ofTheConnection ? $this->connection->rollBack() : $this->connection->executeStatement('ROLLBACK');

        self::assertSame([], $cache->items);
        self::assertSame([], $codes(self::connect(self::params())));
        self::assertCount(1, $cache->items, 'rows read outside a transaction are stored');
    }

    #[DataProvider('valuesThatReadAsSql')]
    #[Group('fail-closed')]
    #[Test]
    public function aValueIsDataWhateverItHolds(string $value): void
    {
        self::assertIsData($this->connection, $value);
    }

    /** @param \Closure(QueryBuilder): QueryBuilder $query */
    #[DataProvider('queriesOfOneTenant')]
    #[Group('fail-closed')]
    #[Test]
    public function aPredicateWithAnOrStaysInItsScope(\Closure $query): void
    {
        self::assertStaysInItsScope($this->connection, $query);
    }

    #[Test]
    public function builderInsertsBindTheirValues(): void
    {
        $this->createTables();

        self::assertSame(1, $this->connection->createQueryBuilder()->insert('kc_parent')->values(['code' => 'one', 'note' => 'n'])->executeStatement());
        self::assertSame('1', $this->connection->lastInsertId($this->sequenceFor('kc_parent')));
        self::assertSame(2, $this->connection->createQueryBuilder()->insert('kc_parent')->bulkValues([['code' => 'two'], ['code' => 'three', 'note' => 'x']])->executeStatement());

        self::assertSame(
            [['code' => 'one', 'note' => 'n'], ['code' => 'three', 'note' => 'x'], ['code' => 'two', 'note' => null]],
            $this->connection->executeQuery('SELECT code, note FROM kc_parent ORDER BY code')->fetchAllAssociative(),
        );
    }

    #[Test]
    public function ANestedRollbackUndoesOnlyItsSavepoint(): void
    {
        $this->createTables();

        $this->connection->beginTransaction();
        $this->connection->insert('kc_parent', ['code' => 'outer']);
        $this->connection->beginTransaction();
        $this->connection->insert('kc_parent', ['code' => 'inner']);
        $this->connection->rollBack();
        $this->connection->commit();

        self::assertSame(['outer'], $this->connection->executeQuery('SELECT code FROM kc_parent')->fetchFirstColumn());
    }

    #[Test]
    #[Group('fail-closed')]
    public function aRejectedBeginNotificationClosesTheServerTransaction(): void
    {
        $failure = new \LogicException('Synthetic begin listener failure.');
        $connection = $this->connectionFailingOn(TransactionBegun::class, 1, $failure);

        try {
            $this->assertListenerFailure($failure, static fn(): mixed => $connection->transactional(
                static fn(): never => throw new \LogicException('Callback must not run.'),
            ));

            self::assertSame(0, $connection->transactionNestingLevel());
            $native = $connection->nativeConnection();
            self::assertInstanceOf(\PDO::class, $native);
            self::assertFalse($native->inTransaction());
        } finally {
            $this->closeOpenTransactions($connection);
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function aRejectedNestedBeginNotificationPreservesTheCallerBoundary(): void
    {
        $this->createTables();
        $failure = new \LogicException('Synthetic nested begin listener failure.');
        $connection = $this->connectionFailingOn(TransactionBegun::class, 2, $failure);
        $other = self::connect(self::params());

        $connection->beginTransaction();
        try {
            $connection->insert('kc_parent', ['code' => 'outer']);
            $this->assertListenerFailure($failure, static fn(): mixed => $connection->transactional(
                static fn(): never => throw new \LogicException('Callback must not run.'),
            ));

            self::assertSame(1, $connection->transactionNestingLevel());
            self::assertSame(['outer'], $connection->executeQuery('SELECT code FROM kc_parent')->fetchFirstColumn());
            self::assertSame([], $other->executeQuery('SELECT code FROM kc_parent')->fetchFirstColumn());
            $connection->commit();
            self::assertSame(['outer'], $other->executeQuery('SELECT code FROM kc_parent')->fetchFirstColumn());
        } finally {
            $this->closeOpenTransactions($connection);
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function aRejectedCommitNotificationDoesNotUndoAVisibleServerWrite(): void
    {
        $this->createTables();
        $failure = new \LogicException('Synthetic commit listener failure.');
        $connection = $this->connectionFailingOn(TransactionCommitted::class, 0, $failure);
        $other = self::connect(self::params());

        try {
            $this->assertListenerFailure($failure, static fn(): mixed => $connection->transactional(
                static fn(DefaultConnection $c): int => $c->insert('kc_parent', ['code' => 'committed']),
            ));

            self::assertSame(0, $connection->transactionNestingLevel());
            self::assertSame(['committed'], $other->executeQuery('SELECT code FROM kc_parent')->fetchFirstColumn());
        } finally {
            $this->closeOpenTransactions($connection);
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function aRejectedSavepointReleaseNotificationDoesNotRollBackTheCaller(): void
    {
        $this->createTables();
        $failure = new \LogicException('Synthetic savepoint release listener failure.');
        $connection = $this->connectionFailingOn(TransactionCommitted::class, 1, $failure);
        $other = self::connect(self::params());

        $connection->beginTransaction();
        try {
            $connection->insert('kc_parent', ['code' => 'outer']);
            $this->assertListenerFailure($failure, static fn(): mixed => $connection->transactional(
                static fn(DefaultConnection $c): int => $c->insert('kc_parent', ['code' => 'inner']),
            ));

            self::assertSame(1, $connection->transactionNestingLevel());
            self::assertSame(['inner', 'outer'], $connection->executeQuery('SELECT code FROM kc_parent ORDER BY code')->fetchFirstColumn());
            self::assertSame([], $other->executeQuery('SELECT code FROM kc_parent')->fetchFirstColumn());
            $connection->commit();
            self::assertSame(['inner', 'outer'], $other->executeQuery('SELECT code FROM kc_parent ORDER BY code')->fetchFirstColumn());
        } finally {
            $this->closeOpenTransactions($connection);
        }
    }

    #[Test]
    public function theIsolationLevelHoldsForTheSession(): void
    {
        $this->connection->setTransactionIsolation(TransactionIsolationLevel::Serializable);
        $this->connection->transactional(static fn(): bool => true);

        self::assertSame('SERIALIZABLE', strtoupper(str_replace(['-', '_'], ' ', $this->sessionIsolation())));
        self::assertSame(TransactionIsolationLevel::Serializable, $this->connection->transactionIsolation());
    }

    /** The second write breaks a unique key, and the first one goes with it. */
    #[Group('fail-closed')]
    #[Test]
    public function aFailedWriteUndoesTheWholeTransaction(): void
    {
        $this->createTables();

        self::assertQueryError(6032, fn(): mixed => $this->connection->transactional(static function (DefaultConnection $c): void {
            $c->insert('kc_parent', ['code' => 'a']);
            $c->insert('kc_parent', ['code' => 'a']);
        }));

        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame([], $this->connection->executeQuery('SELECT code FROM kc_parent')->fetchFirstColumn());
    }

    #[Group('fail-closed')]
    #[Test]
    public function ASessionThatTheServerClosedStoresNothing(): void
    {
        $this->createTables();
        $lost = self::connect(self::params());

        $failure = $this->failureOf(fn(): mixed => $lost->transactional(function (DefaultConnection $c): mixed {
            $c->insert('kc_parent', ['code' => 'before']);
            $this->endSession($c, $this->connection);

            return $c->transactional(static fn(DefaultConnection $c): int => $c->insert('kc_parent', ['code' => 'after']));
        }));

        self::assertLost($failure);
        self::assertSame([0, false], [$lost->transactionNestingLevel(), $lost->isTransactionActive()]);
        self::assertSame([], $this->storedCodes());
    }

    #[Group('fail-closed')]
    #[Test]
    public function byHandTheUsualRollBackFollowsALostSession(): void
    {
        $this->createTables();
        $idle = self::connect(self::params());

        $idle->beginTransaction();
        $idle->insert('kc_parent', ['code' => 'before']);
        $this->keepIdleForTooLong($idle);
        self::assertLost($this->failureOf(static fn(): int => $idle->insert('kc_parent', ['code' => 'after'])));
        self::assertSame(6060, $this->failureOf(static fn(): int => $idle->insert('kc_parent', ['code' => 'after']))?->getCode());
        $idle->rollBack();

        self::assertLost($this->failureOf(static fn(): int => $idle->insert('kc_parent', ['code' => 'after'])));
        self::assertSame([], $this->storedCodes());
    }

    #[Group('fail-closed')]
    #[Test]
    public function aSessionThatIsLostBeforeTheCommitCommitsNothing(): void
    {
        $this->createTables();
        $lost = self::connect(self::params());

        $lost->beginTransaction();
        $lost->insert('kc_parent', ['code' => 'before']);
        $this->endSession($lost, $this->connection);
        self::assertLost($this->failureOf(static function () use ($lost): void {
            $lost->commit();
        }));
        self::assertSame(0, $lost->transactionNestingLevel());
        $lost->rollBack();

        self::assertSame([], $this->storedCodes());
    }

    #[Test]
    #[Group('fail-closed')]
    public function anAdvisoryLockExcludesOtherSessions(): void
    {
        $other = self::connect(self::params());

        $this->connection->beginTransaction();
        $this->connection->advisoryLock(4242);
        self::assertFalse($other->tryAdvisoryLock(4242), 'held by the first session');
        self::assertTrue($this->connection->releaseAdvisoryLock(4242));
        $this->connection->commit();

        $other->beginTransaction();
        self::assertTrue($other->tryAdvisoryLock(4242), 'free again');
        $other->releaseAdvisoryLock(4242);
        $other->commit();
    }

    #[Test]
    public function upsertUpdatesTheRowOrKeepsItWhenOnlyKeysAreGiven(): void
    {
        $this->createTables();
        $platform = $this->connection->platform;
        $this->connection->insert('kc_parent', ['code' => 'a', 'note' => 'first']);

        $this->connection->executeStatement($platform->getUpsertSql('kc_parent', ['code', 'note'], ['code']), ['a', 'second']);
        $this->connection->executeStatement($platform->getUpsertSql('kc_parent', ['code'], ['code']), ['a']);
        $this->connection->executeStatement($platform->getUpsertSql('kc_parent', ['code'], ['code']), ['b']);

        self::assertSame(
            [['code' => 'a', 'note' => 'second'], ['code' => 'b', 'note' => null]],
            $this->connection->executeQuery('SELECT code, note FROM kc_parent ORDER BY code')->fetchAllAssociative(),
        );
    }

    #[Test]
    public function limitBooleanAndTimestampSql(): void
    {
        $this->createTables();
        foreach (['a', 'b', 'c', 'd'] as $code) {
            $this->connection->insert('kc_parent', ['code' => $code]);
        }
        $platform = $this->connection->platform;

        self::assertSame(['b', 'c'], $this->connection->executeQuery($platform->getLimitSql('SELECT code FROM kc_parent ORDER BY code', 2, 1))->fetchFirstColumn());
        self::assertSame(1, $this->connection->executeQuery('SELECT COUNT(*) FROM kc_parent WHERE ' . $platform->getBooleanLiteral(true) . " AND code = 'a'")->fetchOne());
        self::assertNotFalse(strtotime(ScalarValue::asString($this->connection->executeQuery('SELECT ' . $platform->currentTimestampSql())->fetchOne(), 'string')));
    }

    #[Test]
    public function driverOptionsReplaceTheDefaultsAndPreparesAreNative(): void
    {
        $base = self::params();
        $numeric = self::connect(new ConnectionParams(
            driver: $base->driver,
            host: $base->host,
            port: $base->port,
            database: $base->database,
            username: $base->username,
            password: $base->password,
            charset: $base->charset,
            driverOptions: [\PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_NUM],
        ));
        $native = $numeric->nativeConnection();

        self::assertInstanceOf(\PDO::class, $native);
        self::assertSame(\PDO::FETCH_NUM, $native->getAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE));
        self::assertSame(\PDO::ERRMODE_EXCEPTION, $native->getAttribute(\PDO::ATTR_ERRMODE));
        self::assertFalse($native->getAttribute(\PDO::ATTR_EMULATE_PREPARES));
    }

    /** exec('SELECT 1') left a result pending on MySQL and broke the next query (error 2014). */
    #[Test]
    public function pingLeavesTheSessionUsable(): void
    {
        self::assertTrue($this->connection->ping());
        self::assertSame(2, $this->connection->executeQuery('SELECT 2')->fetchOne());
    }

    #[Test]
    public function theInspectorReadsTablesColumnsIndexesAndForeignKeys(): void
    {
        $this->createTables();
        $this->connection->executeStatement('CREATE INDEX kc_child_parent ON kc_child (parent_id)');
        $this->connection->executeStatement('CREATE TABLE kc_pair (a INT NOT NULL, b INT NOT NULL, PRIMARY KEY (a, b))');
        $this->connection->executeStatement(
            'CREATE TABLE kc_pair_ref (id INT NOT NULL PRIMARY KEY, x INT NOT NULL, y INT NOT NULL, parent_id INT NULL, '
            . 'CONSTRAINT kc_pair_ref_pair FOREIGN KEY (x, y) REFERENCES kc_pair (a, b) ON UPDATE CASCADE ON DELETE RESTRICT, '
            . 'CONSTRAINT kc_pair_ref_parent FOREIGN KEY (parent_id) REFERENCES kc_parent (id) ON DELETE SET NULL)',
        );
        $inspector = $this->inspector();

        self::assertSame(['kc_child', 'kc_pair', 'kc_pair_ref', 'kc_parent'], array_values(array_filter($inspector->listTableNames(), static fn(string $name): bool => str_starts_with($name, 'kc_'))));
        self::assertTrue($inspector->tableExists('kc_parent'));
        self::assertFalse($inspector->tableExists('kc_missing_table'));

        $columns = [];
        foreach ($inspector->listTableColumns('kc_parent') as $column) {
            $columns[$column->name] = [$column->nullable, $column->autoIncrement, $column->default];
        }
        self::assertSame([false, true], array_slice($columns['id'], 0, 2));
        self::assertSame([false, false, null], $columns['code']);
        self::assertSame([true, false, null], $columns['note'], 'a nullable column without default has no default');
        self::assertSame([false, false, 'open'], $columns['status'], 'a literal default comes back unquoted');
        self::assertSame([true, false, "it's"], $columns['motto'], 'a quote inside the literal is unescaped');

        $indexes = [];
        foreach ($inspector->listTableIndexes('kc_child') as $index) {
            $indexes[$index->primary ? 'primary' : $index->name] = [$index->columns, $index->unique];
        }
        self::assertSame([['id'], true], $indexes['primary']);
        self::assertSame([['parent_id'], false], $indexes['kc_child_parent']);
        $pairIndexes = $inspector->listTableIndexes('kc_pair');
        self::assertCount(1, $pairIndexes);
        self::assertSame([['a', 'b'], true, true], [$pairIndexes[0]->columns, $pairIndexes[0]->unique, $pairIndexes[0]->primary]);

        $keys = [];
        foreach ($inspector->listTableForeignKeys('kc_pair_ref') as $key) {
            $keys[$key->name] = [$key->localColumns, $key->foreignTable, $key->foreignColumns, $key->onUpdate, $key->onDelete];
        }
        ksort($keys);
        self::assertSame([
            'kc_pair_ref_pair' => [['x', 'y'], 'kc_pair', ['a', 'b'], ReferentialAction::Cascade, ReferentialAction::Restrict],
            'kc_pair_ref_parent' => [['parent_id'], 'kc_parent', ['id'], $this->defaultUpdateAction(), ReferentialAction::SetNull],
        ], $keys);

        $this->assertExplicitSchemaIsRead($inspector);
    }

    /** The catalog holds the default as SQL, with the escapes of the server. */
    #[Test]
    #[TestWith(["it's"], 'a quote')]
    #[TestWith(['C:\\new\\0'], 'backslashes')]
    #[TestWith(["one\r\ntwo\tthree"], 'line breaks')]
    #[TestWith(["a\\'b\\"], 'a backslash before a quote and at the end')]
    #[TestWith(["'a' = 'b'"], 'quotes at both ends')]
    public function theDefaultOfAColumnIsWhatAnInsertStores(string $text): void
    {
        $native = $this->connection->nativeConnection();
        self::assertInstanceOf(\PDO::class, $native);
        $this->connection->executeStatement("CREATE TABLE kc_types (id INT NOT NULL, v VARCHAR(30) DEFAULT {$native->quote($text)})");
        $this->connection->insert('kc_types', ['id' => 1]);

        self::assertSame($text, $this->connection->executeQuery('SELECT v FROM kc_types')->fetchOne());
        self::assertSame($text, $this->inspector()->listTableColumns('kc_types')[1]->default);
    }

    #[Test]
    public function anAliasNamesTheTableOfAnUpdate(): void
    {
        $this->createCodes('a', 'b');

        $updated = $this->connection->createQueryBuilder()->update('kc_types', 'x')->set('code', "'c'")->where("x.code = 'a'")->executeStatement();

        self::assertSame([1, ['b', 'c']], [$updated, $this->codes()]);
    }

    #[Test]
    public function anIndexNamesItsColumnsInItsOwnOrder(): void
    {
        $this->connection->executeStatement('CREATE TABLE kc_types (id INT NOT NULL, customer_id INT NOT NULL, state VARCHAR(10) NOT NULL, PRIMARY KEY (state, id))');
        $this->connection->executeStatement('CREATE INDEX kc_open_orders ON kc_types (state, customer_id, id)');

        self::assertSame(['kc_open_orders' => ['state', 'customer_id', 'id'], 'primary' => ['state', 'id']], $this->indexColumns('kc_types'));
    }

    #[DataProvider('builtInTypeSamples')]
    #[Test]
    public function builtInTypeRoundTrips(string $type, mixed $value): void
    {
        self::assertTypeRoundTrips($this->connection, $this->connection->platform, $type, $value);
    }

    #[DataProvider('floats')]
    #[Test]
    public function aFloatKeepsItsDigits(float $value): void
    {
        self::assertFloatKeepsItsDigits($this->connection, $value);
    }

    /** driverOptions replace the defaults, the error mode too: PDO then answers false and throws nothing. */
    #[Group('fail-closed')]
    #[Test]
    public function aFailedWriteUndoesTheWholeTransactionWhenPdoIsSilent(): void
    {
        $this->createTables();
        $silent = self::connect(self::params(driverOptions: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]));
        $silent->insert('kc_parent', ['code' => 'kept']);

        $failure = $this->failureOf(static fn(): mixed => $silent->transactional(static function (DefaultConnection $c): void {
            $c->insert('kc_parent', ['code' => 'lost']);
            $c->insert('kc_parent', ['code' => 'kept']);
        }));

        self::assertInstanceOf(QueryException::class, $failure);
        self::assertSame(6039, $failure->getCode());
        self::assertSame(0, $silent->transactionNestingLevel());
        self::assertSame(1, (int) ScalarValue::asString($this->connection->executeQuery('SELECT COUNT(*) FROM kc_parent')->fetchOne(), 'count'));
    }

    /** @return iterable<string, array{\Closure(DefaultConnection): mixed}> */
    public static function firstCallsAfterALoss(): iterable
    {
        yield 'a statement with parameters' => [static fn(DefaultConnection $c): int => $c->insert('kc_parent', ['code' => 'after'])];
        yield 'a statement without them' => [static fn(DefaultConnection $c): int => $c->executeStatement('DELETE FROM kc_parent')];
        yield 'the begin of a transaction' => [static fn(DefaultConnection $c): null => $c->beginTransaction()];
    }

    /**
     * No exception and no text says it, and 6039 would say that trying again is of no use.
     *
     * @param \Closure(DefaultConnection): mixed $call
     */
    #[DataProvider('firstCallsAfterALoss')]
    #[Group('fail-closed')]
    #[Test]
    public function aLostSessionIsToldWhenPdoIsSilent(\Closure $call): void
    {
        $this->createTables();
        $silent = self::connect(self::params(driverOptions: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]));
        $this->endSession($silent, $this->connection);

        self::assertLost($this->failureOf(static fn(): mixed => $call($silent)));
        self::assertLost($this->failureOf(static fn(): mixed => $call($silent)));
    }

    protected function failureOf(\Closure $operation): ?\Throwable
    {
        try {
            $operation();
        } catch (\Throwable $e) {
            return $e;
        }

        return null;
    }

    private static function assertLost(?\Throwable $failure): void
    {
        self::assertInstanceOf(ConnectionException::class, $failure);
        self::assertSame(6011, $failure->getCode());
    }

    protected function assertNoTransaction(): void
    {
        $native = $this->connection->nativeConnection();
        self::assertInstanceOf(\PDO::class, $native);
        self::assertSame([0, false, false], [$this->connection->transactionNestingLevel(), $this->connection->isTransactionActive(), $native->inTransaction()]);
    }

    /** @return array<int, mixed> what another session sees in kc_parent */
    protected function storedCodes(): array
    {
        return self::connect(self::params())->executeQuery('SELECT code FROM kc_parent ORDER BY code')->fetchFirstColumn();
    }

    protected function createTables(): void
    {
        $this->connection->executeStatement(
            'CREATE TABLE kc_parent (' . $this->autoIncrementKey() . ", code VARCHAR(20) NOT NULL UNIQUE, note VARCHAR(50) NULL, status VARCHAR(10) NOT NULL DEFAULT 'open', motto VARCHAR(20) NULL DEFAULT 'it''s')",
        );
        $this->connection->executeStatement(
            'CREATE TABLE kc_child (' . $this->autoIncrementKey() . ', parent_id INT NOT NULL, CONSTRAINT kc_child_fk FOREIGN KEY (parent_id) REFERENCES kc_parent (id) ON DELETE CASCADE)',
        );
    }

    protected function createCodes(string ...$codes): void
    {
        $this->connection->executeStatement('CREATE TABLE kc_types (code VARCHAR(10) NOT NULL)');
        foreach ($codes as $code) {
            $this->connection->insert('kc_types', ['code' => $code]);
        }
    }

    /** @return array<int, mixed> */
    protected function codes(): array
    {
        return $this->connection->executeQuery('SELECT code FROM kc_types ORDER BY code')->fetchFirstColumn();
    }

    /** @return array<string, array<int, string>> the columns of each index by its name, which the servers choose for a primary key */
    protected function indexColumns(string $table): array
    {
        $columns = [];
        foreach ($this->inspector()->listTableIndexes($table) as $index) {
            $columns[$index->primary ? 'primary' : $index->name] = $index->columns;
        }
        ksort($columns);

        return $columns;
    }

    /** @param array<int, mixed> $driverOptions */
    protected static function params(?string $password = null, ?string $database = null, ?string $tlsCaFile = null, bool $persistent = false, array $driverOptions = [], ?string $charset = null): ConnectionParams
    {
        $url = getenv(static::urlVariable());
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('set ' . static::urlVariable() . ' to run these tests against a server');
        }
        $params = (new DsnParser())->parse($url);

        return new ConnectionParams(
            driver: $params->driver,
            host: $params->host,
            port: $params->port,
            database: $database ?? $params->database,
            username: $params->username,
            password: $password ?? $params->password,
            charset: $charset ?? $params->charset,
            driverOptions: $persistent ? [\PDO::ATTR_PERSISTENT => true] : $driverOptions,
            tlsCaFile: $tlsCaFile,
        );
    }

    protected static function connect(ConnectionParams $params): DefaultConnection
    {
        return (new ConnectionFactory())->createConnection($params);
    }

    /** A connection of the tenant with a persistent session. */
    private static function openedFor(?string $tenant): DefaultConnection
    {
        return (new ConnectionFactory([new TenancyMiddleware(static fn(): ?string => $tenant)]))->createConnection(self::params(persistent: true));
    }

    /** @param class-string<TransactionBegun|TransactionCommitted> $eventType */
    private function connectionFailingOn(string $eventType, int $level, \LogicException $failure): DefaultConnection
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function (object $event) use ($eventType, $level, $failure): object {
            if ($event instanceof $eventType && $event->nestingLevel === $level) {
                throw $failure;
            }

            return $event;
        });

        return (new ConnectionFactory(eventDispatcher: $dispatcher))->createConnection(self::params());
    }

    private function assertListenerFailure(\LogicException $failure, \Closure $operation): void
    {
        try {
            $operation();
            self::fail('The listener failure must propagate.');
        } catch (\LogicException $caught) {
            self::assertSame($failure, $caught);
        }
    }

    private function closeOpenTransactions(DefaultConnection $connection): void
    {
        while ($connection->transactionNestingLevel() > 0) {
            $connection->rollBack();
        }
    }

    private function dropTables(): void
    {
        foreach (['kc_pair_ref', 'kc_pair', 'kc_child', 'kc_parent', 'kc_types'] as $table) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS ' . $table);
        }
    }

    private function expectRefusal(ConnectionParams $params, int $code): void
    {
        try {
            self::connect($params);
            self::fail('the server accepted the connection');
        } catch (DatabaseException $e) {
            self::assertSame($code, $e->getCode());
            self::assertInstanceOf(\PDOException::class, $e->getPrevious());
        }
    }

    private static function assertQueryError(int $code, \Closure $statement): void
    {
        try {
            $statement();
            self::fail("expected the database error {$code}");
        } catch (DatabaseException $e) {
            self::assertInstanceOf(QueryException::class, $e);
            self::assertSame($code, $e->getCode());
            self::assertInstanceOf(\PDOException::class, $e->getPrevious());
        }
    }
}
