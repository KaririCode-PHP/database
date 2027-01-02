<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Enum\ReferentialAction;
use KaririCode\Database\Enum\TransactionIsolationLevel;
use KaririCode\Database\Exception\PlatformException;
use KaririCode\Database\Exception\UnsupportedFeatureException;
use KaririCode\Database\Core\Platform\MySqlPlatform;
use KaririCode\Database\Core\Platform\PostgreSqlPlatform;
use KaririCode\Database\Core\Platform\SqlitePlatform;
use KaririCode\Database\Core\Schema\SqliteSchemaInspector;
use KaririCode\Database\Tests\Support\Sqlite;
use KaririCode\Database\ValueObject\ColumnMetadata;
use KaririCode\Database\ValueObject\ForeignKeyMetadata;
use KaririCode\Database\ValueObject\IndexMetadata;
use KaririCode\Database\ValueObject\PlatformVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Pins the identifier quoting, the literals, the limits, the isolation
 * levels and the capabilities of each dialect and, for SQLite, bulk-insert
 * SQL, the version thresholds of savepoints and bound parameters, and what
 * the schema inspector reads from PRAGMA output: nullability,
 * auto-increment, index kinds and composite foreign keys with their actions.
 */
#[CoversClass(MySqlPlatform::class)]
#[CoversClass(PostgreSqlPlatform::class)]
#[CoversClass(SqlitePlatform::class)]
#[CoversClass(SqliteSchemaInspector::class)]
#[CoversClass(TransactionIsolationLevel::class)]
final class PlatformAndSchemaTest extends TestCase
{
    /** @return iterable<string, array{Platform, string, string}> */
    public static function namesWithAQuote(): iterable
    {
        yield 'SQLite' => [self::platform(3, 45), 'a"b', '"a""b"'];
        yield 'PostgreSQL' => [new PostgreSqlPlatform(new PlatformVersion('postgresql', 16)), 'a"b', '"a""b"'];
        yield 'MySQL and MariaDB' => [new MySqlPlatform(new PlatformVersion('mysql', 8, 4)), 'a`b', '`a``b`'];
    }

    /** A name cannot end its own quotes, in the dialect of any server. */
    #[DataProvider('namesWithAQuote')]
    #[Test]
    public function identifiersDoubleTheirQuotes(Platform $platform, string $name, string $quoted): void
    {
        self::assertSame($quoted, $platform->quoteIdentifier($name));
    }

    /** @return iterable<string, array{Platform}> */
    public static function dialects(): iterable
    {
        yield 'SQLite' => [self::platform(3, 45)];
        yield 'PostgreSQL' => [new PostgreSqlPlatform(new PlatformVersion('postgresql', 16))];
        yield 'MySQL and MariaDB' => [new MySqlPlatform(new PlatformVersion('mysql', 8, 4))];
    }

    #[DataProvider('dialects')]
    #[Test]
    public function aLimitIsWrittenAfterTheQueryWithTheOffsetThatMovesIt(Platform $platform): void
    {
        self::assertSame('SELECT 1 LIMIT 5', $platform->getLimitSql('SELECT 1', 5));
        self::assertSame('SELECT 1 LIMIT 5 OFFSET 10', $platform->getLimitSql(query: 'SELECT 1', limit: 5, offset: 10));
        self::assertSame('SELECT 1 LIMIT 5', $platform->getLimitSql(query: 'SELECT 1', limit: 5, offset: 0), 'the first page');
        self::assertSame('SELECT 1 LIMIT 0', $platform->getLimitSql('SELECT 1', 0), 'no row is not every row');
        self::assertSame('SELECT 1', $platform->getLimitSql('SELECT 1', null));
    }

    /** @return iterable<string, array{Platform, string, list<string>}> the time of the server, and the literals of true and false */
    public static function literals(): iterable
    {
        yield 'SQLite' => [self::platform(3, 45), "datetime('now')", ['1', '0']];
        yield 'PostgreSQL' => [new PostgreSqlPlatform(new PlatformVersion('postgresql', 16)), 'CURRENT_TIMESTAMP', ['TRUE', 'FALSE']];
        yield 'MySQL and MariaDB' => [new MySqlPlatform(new PlatformVersion('mysql', 8, 4)), 'NOW()', ['1', '0']];
    }

    /** @param list<string> $booleans */
    #[DataProvider('literals')]
    #[Test]
    public function eachDialectWritesItsOwnLiterals(Platform $platform, string $now, array $booleans): void
    {
        self::assertSame($now, $platform->currentTimestampSql());
        self::assertSame($booleans, [$platform->getBooleanLiteral(true), $platform->getBooleanLiteral(false)]);
    }

    #[Test]
    public function sqliteReadsItsLiteralsAsTheTimeInUtcAndAsABoolean(): void
    {
        $connection = Sqlite::connection();
        $platform = $connection->platform;
        $before = gmdate('Y-m-d H:i:s');

        $now = $connection->executeQuery('SELECT ' . $platform->currentTimestampSql())->fetchOne();

        self::assertGreaterThanOrEqual($before, $now);
        self::assertLessThanOrEqual(gmdate('Y-m-d H:i:s'), $now);
        self::assertSame([1], $connection->executeQuery('SELECT 1 WHERE ' . $platform->getBooleanLiteral(true))->fetchFirstColumn());
        self::assertSame([], $connection->executeQuery('SELECT 1 WHERE ' . $platform->getBooleanLiteral(false))->fetchFirstColumn());
    }

    /** @return iterable<string, array{Platform, bool, bool, bool}> SPEC-001 §6: RETURNING, common table expressions and JSON */
    public static function capabilities(): iterable
    {
        $mySql = static fn(int $major, int $minor): Platform => new MySqlPlatform(new PlatformVersion('mysql', $major, $minor));
        $mariaDb = static fn(int $major, int $minor): Platform => new MySqlPlatform(new PlatformVersion('mariadb', $major, $minor));
        $postgreSql = static fn(int $major, int $minor): Platform => new PostgreSqlPlatform(new PlatformVersion('postgresql', $major, $minor));

        yield 'MySQL 5.6' => [$mySql(5, 6), false, false, false];
        yield 'MySQL 5.7' => [$mySql(5, 7), false, false, true];
        yield 'MySQL 8.0' => [$mySql(8, 0), false, true, true];
        yield 'MySQL 9.4' => [$mySql(9, 4), false, true, true];
        yield 'MariaDB 10.1' => [$mariaDb(10, 1), false, false, false];
        yield 'MariaDB 10.2' => [$mariaDb(10, 2), false, true, true];
        yield 'MariaDB 10.4' => [$mariaDb(10, 4), false, true, true];
        yield 'MariaDB 10.5' => [$mariaDb(10, 5), true, true, true];
        yield 'MariaDB 11.0' => [$mariaDb(11, 0), true, true, true];
        yield 'PostgreSQL 9.3' => [$postgreSql(9, 3), true, true, false];
        yield 'PostgreSQL 9.4' => [$postgreSql(9, 4), true, true, true];
        yield 'PostgreSQL 16' => [$postgreSql(16, 0), true, true, true];
        yield 'SQLite 3.7' => [self::platform(3, 7), false, false, false];
        yield 'SQLite 3.8' => [self::platform(3, 8), false, true, false];
        yield 'SQLite 3.34' => [self::platform(3, 34), false, true, false];
        yield 'SQLite 3.35' => [self::platform(3, 35), true, true, false];
        yield 'SQLite 3.37' => [self::platform(3, 37), true, true, false];
        yield 'SQLite 3.38' => [self::platform(3, 38), true, true, true];
    }

    #[DataProvider('capabilities')]
    #[Test]
    public function theVersionDecidesWhatTheServerSupports(Platform $platform, bool $returning, bool $commonTableExpressions, bool $json): void
    {
        self::assertSame(
            [$returning, $commonTableExpressions, $json],
            [$platform->supportsReturning(), $platform->supportsCommonTableExpressions(), $platform->supportsJsonOperations()],
        );
    }

    /** MySQL calls a database a schema, and has none inside it. */
    #[Test]
    public function onlyPostgreSqlHasSchemasAndOnlySqliteHasNoAdvisoryLocks(): void
    {
        $supports = [];
        foreach (self::dialects() as $dialect => [$platform]) {
            $supports[$dialect] = [$platform->supportsSchemas(), $platform->supportsAdvisoryLocks()];
        }

        self::assertSame(['SQLite' => [false, false], 'PostgreSQL' => [true, true], 'MySQL and MariaDB' => [false, true]], $supports);
    }

    #[Group('fail-closed')]
    #[Test]
    public function sqliteWritesNoSqlForAnAdvisoryLock(): void
    {
        $platform = self::platform(3, 45);

        foreach ([$platform->getAdvisoryLockSql(...), $platform->getTryAdvisoryLockSql(...)] as $lock) {
            try {
                $lock(7);
                self::fail('a lock that nobody holds was promised');
            } catch (PlatformException $e) {
                self::assertSame(6083, $e->getCode());
            }
        }

        self::assertNull($platform->getReleaseAdvisoryLockSql(7));
    }

    /** @return iterable<string, array{TransactionIsolationLevel, string}> */
    public static function isolationLevels(): iterable
    {
        yield 'read uncommitted' => [TransactionIsolationLevel::ReadUncommitted, 'READ UNCOMMITTED'];
        yield 'read committed' => [TransactionIsolationLevel::ReadCommitted, 'READ COMMITTED'];
        yield 'repeatable read' => [TransactionIsolationLevel::RepeatableRead, 'REPEATABLE READ'];
        yield 'serializable' => [TransactionIsolationLevel::Serializable, 'SERIALIZABLE'];
    }

    /** The name is a string to PostgreSQL, in lower case, and keywords to MySQL. */
    #[DataProvider('isolationLevels')]
    #[Test]
    public function theServersKnowEachIsolationLevelByItsName(TransactionIsolationLevel $level, string $name): void
    {
        self::assertSame($name, $level->toSql());
        self::assertSame("SET SESSION TRANSACTION ISOLATION LEVEL {$name}", (new MySqlPlatform(new PlatformVersion('mysql', 8)))->transactionIsolationSql($level));
        self::assertSame(
            "SET default_transaction_isolation TO '" . strtolower($name) . "'",
            (new PostgreSqlPlatform(new PlatformVersion('postgresql', 16)))->transactionIsolationSql($level),
        );
    }

    #[TestWith([TransactionIsolationLevel::ReadUncommitted, 1])]
    #[TestWith([TransactionIsolationLevel::Serializable, 0])]
    #[Test]
    public function sqliteReadsUncommittedRowsOnlyAtTheLevelThatAllowsIt(TransactionIsolationLevel $level, int $pragma): void
    {
        $connection = Sqlite::connection();
        $connection->setTransactionIsolation(TransactionIsolationLevel::ReadUncommitted);

        $connection->setTransactionIsolation($level);

        self::assertSame($level, $connection->transactionIsolation());
        self::assertSame($pragma, $connection->executeQuery('PRAGMA read_uncommitted')->fetchOne());
    }

    #[Group('fail-closed')]
    #[Test]
    public function sqliteRefusesALevelItLacksAndKeepsTheOneItHas(): void
    {
        $connection = Sqlite::connection();
        $connection->setTransactionIsolation(TransactionIsolationLevel::Serializable);

        foreach ([TransactionIsolationLevel::ReadCommitted, TransactionIsolationLevel::RepeatableRead] as $level) {
            try {
                $connection->setTransactionIsolation($level);
                self::fail('SQLite has no such level');
            } catch (UnsupportedFeatureException $e) {
                self::assertSame([6080, "isolation level {$level->toSql()}"], [$e->getCode(), $e->feature]);
            }
        }

        self::assertSame(TransactionIsolationLevel::Serializable, $connection->transactionIsolation());
    }

    #[Test]
    public function bulkInsertQuotesTableAndColumnsAndRepeatsTheRowPlaceholder(): void
    {
        self::assertSame(
            'INSERT INTO "t" ("id", "na""me") VALUES (?, ?), (?, ?), (?, ?)',
            self::platform(3, 45)->getBulkInsertSql('t', ['id', 'na"me'], 3),
        );
    }

    /** @return iterable<string, array{int, int, bool}> */
    public static function savepointVersions(): iterable
    {
        yield '2.9' => [2, 9, false];
        yield '3.5' => [3, 5, false];
        yield '3.6' => [3, 6, true];
        yield '4.0' => [4, 0, true];
    }

    #[DataProvider('savepointVersions')]
    #[Test]
    public function savepointsNeedSqliteThreeSix(int $major, int $minor, bool $supported): void
    {
        self::assertSame($supported, self::platform($major, $minor)->supportsSavepoints());
    }

    /** @return iterable<string, array{int, int, int}> */
    public static function placeholderVersions(): iterable
    {
        yield '2.40' => [2, 40, 999];
        yield '3.31' => [3, 31, 999];
        yield '3.32' => [3, 32, 32766];
        yield '4.0' => [4, 0, 32766];
    }

    #[DataProvider('placeholderVersions')]
    #[Test]
    public function thePlaceholderLimitRisesInSqliteThreeThirtyTwo(int $major, int $minor, int $limit): void
    {
        self::assertSame($limit, self::platform($major, $minor)->maxPlaceholders());
    }

    #[Test]
    public function theInspectorReadsColumnsIndexesAndForeignKeys(): void
    {
        $connection = Sqlite::connection();
        foreach ([
            'CREATE TABLE parent (id integer PRIMARY KEY, a TEXT NOT NULL, b TEXT, UNIQUE (a, b))',
            'CREATE TABLE codes (code TEXT PRIMARY KEY, n INTEGER)',
            'CREATE TABLE child (id INTEGER PRIMARY KEY, pa TEXT, pb TEXT, other_id INTEGER, '
                . 'FOREIGN KEY (pa, pb) REFERENCES parent (a, b) ON UPDATE CASCADE ON DELETE SET NULL, '
                . 'FOREIGN KEY (other_id) REFERENCES parent (id))',
            'CREATE INDEX child_pa ON child (pa)',
            'CREATE UNIQUE INDEX child_other ON child (other_id)',
        ] as $ddl) {
            $connection->executeStatement($ddl);
        }
        $inspector = new SqliteSchemaInspector($connection);

        $parent = self::byName($inspector->listTableColumns('parent'));
        self::assertTrue($parent['id']->autoIncrement, 'a lower-case integer primary key is the rowid');
        self::assertFalse($parent['a']->nullable);
        self::assertTrue($parent['b']->nullable);
        self::assertFalse($parent['a']->autoIncrement);

        $codes = self::byName($inspector->listTableColumns('codes'));
        self::assertFalse($codes['code']->autoIncrement, 'a TEXT primary key is not auto-increment');
        self::assertFalse($codes['n']->autoIncrement, 'an INTEGER column outside the key is not auto-increment');

        $childIndexes = self::byName($inspector->listTableIndexes('child'));
        self::assertSame(['child_other', 'child_pa'], self::sortedKeys($childIndexes));
        self::assertFalse($childIndexes['child_pa']->primary);
        self::assertFalse($childIndexes['child_pa']->unique);
        self::assertTrue($childIndexes['child_other']->unique);
        self::assertFalse($childIndexes['child_other']->primary);

        $parentIndexes = $inspector->listTableIndexes('parent');
        self::assertCount(1, $parentIndexes);
        self::assertSame([false, true], [$parentIndexes[0]->primary, $parentIndexes[0]->unique], 'the index of a UNIQUE constraint is no primary key');

        $keys = $inspector->listTableForeignKeys('child');
        self::assertCount(2, $keys);
        $composite = self::onlyWithTwoColumns($keys);
        self::assertSame(['pa', 'pb'], $composite->localColumns);
        self::assertSame(['a', 'b'], $composite->foreignColumns);
        self::assertSame('parent', $composite->foreignTable);
        self::assertSame(ReferentialAction::Cascade, $composite->onUpdate);
        self::assertSame(ReferentialAction::SetNull, $composite->onDelete);
    }

    /** Only the names that begin with "sqlite_" belong to SQLite, and "_" stands for any character in a LIKE. */
    #[Test]
    public function everyTableOfTheApplicationIsListed(): void
    {
        $connection = Sqlite::connection();
        foreach (['CREATE TABLE sqlitebrowser (id INTEGER PRIMARY KEY AUTOINCREMENT)', 'CREATE TABLE sqlite2021 (n INTEGER)', 'CREATE TABLE sqlite (n INTEGER)'] as $ddl) {
            $connection->executeStatement($ddl);
        }
        $inspector = new SqliteSchemaInspector($connection);

        self::assertTrue($inspector->tableExists('sqlite_sequence'), 'the catalog has a table of SQLite');
        self::assertSame(['sqlite', 'sqlite2021', 'sqlitebrowser'], $inspector->listTableNames());
    }

    /** @return iterable<string, array{string, string, list<string>, list<string>}> the table that is referenced, the key, its columns and those that it refers to */
    public static function keysThatNameNoColumn(): iterable
    {
        yield 'one column' => ['id INTEGER PRIMARY KEY, name TEXT', 'FOREIGN KEY (x) REFERENCES parent', ['x'], ['id']];
        yield 'two columns, in the order of the primary key' => ['a INTEGER, b INTEGER, PRIMARY KEY (b, a)', 'FOREIGN KEY (x, y) REFERENCES parent', ['x', 'y'], ['b', 'a']];
        yield 'a table without a primary key' => ['id INTEGER', 'FOREIGN KEY (x) REFERENCES parent', ['x'], []];
        yield 'beside one that names its columns' => ['id INTEGER PRIMARY KEY, a INTEGER, b INTEGER, UNIQUE (a, b)', 'FOREIGN KEY (x, y) REFERENCES parent (b, a)', ['x', 'y'], ['b', 'a']];
    }

    /**
     * @param list<string> $local
     * @param list<string> $foreign
     */
    #[DataProvider('keysThatNameNoColumn')]
    #[Test]
    public function aForeignKeyRefersToThePrimaryKeyUnlessItNamesItsColumns(string $parent, string $key, array $local, array $foreign): void
    {
        $connection = Sqlite::connection();
        $connection->executeStatement("CREATE TABLE parent ({$parent})");
        $connection->executeStatement("CREATE TABLE child (x INTEGER, y INTEGER, {$key})");

        [$reported] = (new SqliteSchemaInspector($connection))->listTableForeignKeys('child');

        self::assertSame(['parent', $local, $foreign], [$reported->foreignTable, $reported->localColumns, $reported->foreignColumns]);
    }

    #[Test]
    public function anIndexNamesItsColumnsInItsOwnOrderAndKeepsThePlaceOfAnExpression(): void
    {
        $connection = Sqlite::connection();
        $connection->executeStatement('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, tenant INTEGER, UNIQUE (tenant, id))');
        $connection->executeStatement('CREATE INDEX users_mixed ON users (tenant, lower(email), id)');
        $connection->executeStatement('CREATE INDEX users_expression ON users (lower(email))');

        $indexes = self::byName((new SqliteSchemaInspector($connection))->listTableIndexes('users'));

        self::assertSame(['tenant', '', 'id'], $indexes['users_mixed']->columns);
        self::assertSame([''], $indexes['users_expression']->columns);
        self::assertSame(['tenant', 'id'], $indexes['sqlite_autoindex_users_1']->columns);
    }

    #[Test]
    public function defaultsComeBackAsTheirValues(): void
    {
        $connection = Sqlite::connection();
        $connection->executeStatement("CREATE TABLE d (a TEXT DEFAULT 'open', b TEXT DEFAULT NULL, c INT DEFAULT 5, e TEXT DEFAULT 'it''s', f TEXT DEFAULT CURRENT_TIMESTAMP, g TEXT, h TEXT DEFAULT 'null', i TEXT DEFAULT ('a' || 'b'), j TEXT DEFAULT 'one\ntwo', k TEXT DEFAULT '''')");

        $defaults = [];
        foreach ((new SqliteSchemaInspector($connection))->listTableColumns('d') as $column) {
            $defaults[$column->name] = $column->default;
        }

        self::assertSame(['a' => 'open', 'b' => null, 'c' => '5', 'e' => "it's", 'f' => 'CURRENT_TIMESTAMP', 'g' => null, 'h' => 'null', 'i' => "'a' || 'b'", 'j' => "one\ntwo", 'k' => "'"], $defaults);
    }

    private static function platform(int $major, int $minor): SqlitePlatform
    {
        return new SqlitePlatform(new PlatformVersion('sqlite', $major, $minor));
    }

    /**
     * @template T of ColumnMetadata|IndexMetadata
     * @param array<int, T> $items
     * @return array<string, T>
     */
    private static function byName(array $items): array
    {
        $named = [];
        foreach ($items as $item) {
            $named[$item->name] = $item;
        }

        return $named;
    }

    /**
     * @param array<string, mixed> $items
     * @return list<string>
     */
    private static function sortedKeys(array $items): array
    {
        $keys = array_keys($items);
        sort($keys);

        return $keys;
    }

    /** @param array<int, ForeignKeyMetadata> $keys */
    private static function onlyWithTwoColumns(array $keys): ForeignKeyMetadata
    {
        $matches = array_values(array_filter($keys, static fn(ForeignKeyMetadata $key): bool => count($key->localColumns) === 2));
        self::assertCount(1, $matches);

        return $matches[0];
    }

    /** Without them a partial index looks unique for the whole table, and an expression is an empty string. */
    #[Test]
    public function anIndexTellsItsConditionItsExpressionsAndWhatMadeIt(): void
    {
        $connection = Sqlite::connection();
        $connection->executeStatement('CREATE TABLE users (email TEXT, "a,b" TEXT, state TEXT, deleted_at TEXT, tenant INTEGER UNIQUE, PRIMARY KEY (email, tenant))');
        $connection->executeStatement(<<<'SQL'
            CREATE UNIQUE INDEX "live (users)" ON users ( lower(email || ',)') DESC, "a,b" ASC /* , */, substr(state, 1, 2) COLLATE NOCASE )
            -- the rows in use
            WHERE deleted_at IS NULL AND state <> ' WHERE '
            SQL);

        $indexes = self::byName((new SqliteSchemaInspector($connection))->listTableIndexes('users'));

        $live = $indexes['live (users)'];
        self::assertSame(['', 'a,b', ''], $live->columns);
        self::assertSame([0 => "lower(email || ',)')", 2 => 'substr(state, 1, 2) COLLATE NOCASE'], $live->expressions);
        self::assertSame(["deleted_at IS NULL AND state <> ' WHERE '", true, false], [$live->condition, $live->unique, $live->primary]);
        self::assertSame([['tenant'], true, false, null, []], [$indexes['sqlite_autoindex_users_1']->columns, $indexes['sqlite_autoindex_users_1']->unique, $indexes['sqlite_autoindex_users_1']->primary, $indexes['sqlite_autoindex_users_1']->condition, $indexes['sqlite_autoindex_users_1']->expressions]);
        self::assertSame([['email', 'tenant'], true], [$indexes['sqlite_autoindex_users_2']->columns, $indexes['sqlite_autoindex_users_2']->primary]);
    }

    #[Test]
    public function aGeneratedColumnIsAColumn(): void
    {
        $connection = Sqlite::connection();
        $connection->executeStatement('CREATE TABLE lines (price INTEGER, n INTEGER, total INTEGER GENERATED ALWAYS AS (price * n) STORED, twice INTEGER AS (n * 2))');

        self::assertSame(['price', 'n', 'total', 'twice'], array_column((new SqliteSchemaInspector($connection))->listTableColumns('lines'), 'name'));
    }
}
