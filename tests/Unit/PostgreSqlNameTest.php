<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Platform\MySqlPlatform;
use KaririCode\Database\Core\Platform\PostgreSqlName;
use KaririCode\Database\Core\Platform\PostgreSqlPlatform;
use KaririCode\Database\Core\Platform\SqlitePlatform;
use KaririCode\Database\Core\Schema\PostgreSqlSchemaInspector;
use KaririCode\Database\Exception\DatabaseNotFoundException;
use KaririCode\Database\Exception\SchemasNotSupportedException;
use KaririCode\Database\ValueObject\PlatformVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** A schema that the application names itself; the name of a tenant is in TenancyMiddlewareTest, that of a database in DialectAndTypeFixesTest. */
#[CoversClass(PostgreSqlName::class)]
#[CoversClass(PostgreSqlPlatform::class)]
#[CoversClass(PostgreSqlSchemaInspector::class)]
#[CoversClass(MySqlPlatform::class)]
#[CoversClass(SqlitePlatform::class)]
final class PostgreSqlNameTest extends TestCase
{
    #[Test]
    #[TestWith(['tenant_42'])]
    #[TestWith(['a", public; DROP SCHEMA "b'])]
    #[TestWith(['xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'], '63 bytes')]
    public function eachPlatformWritesTheStatementOfItsServer(string $schema): void
    {
        self::assertSame('SET search_path TO "' . str_replace('"', '""', $schema) . '", public', self::postgreSql()->getSetSchemaPathSql($schema));
        self::assertSame("USE `{$schema}`", (new MySqlPlatform(new PlatformVersion('mysql', 8, 4)))->getSetSchemaPathSql($schema));

        $this->expectExceptionObject(SchemasNotSupportedException::byPlatform());
        (new SqlitePlatform(new PlatformVersion('sqlite', 3, 45)))->getSetSchemaPathSql($schema);
    }

    /** An exception in place of the statement: a session that is open stays in the schema that it has. */
    #[Group('fail-closed')]
    #[Test]
    #[TestWith(['xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'], '64 bytes')]
    #[TestWith(['éééééééééééééééééééééééééééééééé'], '32 characters of two bytes')]
    #[TestWith(['$user'])]
    public function aSchemaThatTheServerWouldReplaceGetsNoStatement(string $schema): void
    {
        $this->expectExceptionObject($schema === '$user' ? DatabaseNotFoundException::schemaNamedAfterAccount() : DatabaseNotFoundException::nameOver63Bytes());

        self::postgreSql()->getSetSchemaPathSql($schema);
    }

    /** The platform does not know the charset of the session, so other bytes may be letters in it. */
    #[Group('fail-closed')]
    #[Test]
    public function aDatabaseThatMySqlWouldReplaceGetsNoStatement(): void
    {
        $mySql = new MySqlPlatform(new PlatformVersion('mysql', 8, 4));
        self::assertSame("USE `jos\xE9`", $mySql->getSetSchemaPathSql("jos\xE9"));

        $this->expectExceptionObject(DatabaseNotFoundException::characterMySqlDrops());
        $mySql->getSetSchemaPathSql('shop_😀');
    }

    /** @return iterable<string, array{\Closure(PostgreSqlSchemaInspector, string): mixed}> */
    public static function questionsAboutASchema(): iterable
    {
        yield 'its tables' => [static fn(PostgreSqlSchemaInspector $i, string $schema): mixed => $i->listTableNames($schema)];
        yield 'one table' => [static fn(PostgreSqlSchemaInspector $i, string $schema): mixed => $i->tableExists('orders', $schema)];
        yield 'columns' => [static fn(PostgreSqlSchemaInspector $i, string $schema): mixed => $i->listTableColumns('orders', $schema)];
        yield 'indexes' => [static fn(PostgreSqlSchemaInspector $i, string $schema): mixed => $i->listTableIndexes('orders', $schema)];
        yield 'foreign keys' => [static fn(PostgreSqlSchemaInspector $i, string $schema): mixed => $i->listTableForeignKeys('orders', $schema)];
    }

    /**
     * The server cuts the name in a comparison too, and would describe the schema of another tenant.
     *
     * @param \Closure(PostgreSqlSchemaInspector, string): mixed $ask
     */
    #[DataProvider('questionsAboutASchema')]
    #[Group('fail-closed')]
    #[Test]
    public function theInspectorAsksNothingAboutASchemaThatTheServerWouldReplace(\Closure $ask): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('executeQuery');

        $this->expectExceptionObject(DatabaseNotFoundException::nameOver63Bytes());
        $ask(new PostgreSqlSchemaInspector($connection), str_repeat('x', 64));
    }

    private static function postgreSql(): PostgreSqlPlatform
    {
        return new PostgreSqlPlatform(new PlatformVersion('postgresql', 16));
    }
}
