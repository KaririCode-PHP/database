<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Core\Cache\CachedResult;
use KaririCode\Database\Core\Connection\DefaultConnection;
use KaririCode\Database\Core\Platform\MySqlPlatform;
use KaririCode\Database\Core\Schema\MySqlSchemaInspector;
use KaririCode\Database\Tests\Support\ScriptedSession;
use KaririCode\Database\ValueObject\PlatformVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pins what the two servers write for the same default: CI runs MariaDB,
 * so the bare text of MySQL is read from its answer here.
 */
#[CoversClass(MySqlSchemaInspector::class)]
final class MySqlSchemaInspectorTest extends TestCase
{
    /** @return iterable<string, array{string, ?string, ?string}> the server, what its catalog says and the default of the column */
    public static function defaults(): iterable
    {
        yield 'MySQL: a text' => ['mysql', 'draft', 'draft'];
        yield 'MySQL: no default' => ['mysql', null, null];
        yield 'MySQL: the word NULL is a text' => ['mysql', 'NULL', 'NULL'];
        yield 'MySQL: quotes belong to the text' => ['mysql', "'draft'", "'draft'"];
        yield 'MySQL: a backslash and two quotes belong to the text' => ['mysql', "'a\\nb''c'", "'a\\nb''c'"];
        yield 'MySQL: an expression' => ['mysql', 'CURRENT_TIMESTAMP', 'CURRENT_TIMESTAMP'];
        yield 'MariaDB: a text' => ['mariadb', "'draft'", 'draft'];
        yield 'MariaDB: no default for a column that may not be null' => ['mariadb', null, null];
        yield 'MariaDB: no default for a column that may be null' => ['mariadb', 'NULL', null];
        yield 'MariaDB: the word NULL as a text' => ['mariadb', "'NULL'", 'NULL'];
        yield 'MariaDB: a text with a quote' => ['mariadb', "'it''s'", "it's"];
        yield 'MariaDB: an empty text' => ['mariadb', "''", ''];
        yield 'MariaDB: a line break, a return and a NUL byte' => ['mariadb', "'a\\nb\\rc\\0d'", "a\nb\rc\0d"];
        yield 'MariaDB: a backslash' => ['mariadb', "'C:\\\\temp'", 'C:\\temp'];
        yield 'MariaDB: a backslash before a letter of an escape' => ['mariadb', "'C:\\\\new'", 'C:\\new'];
        yield 'MariaDB: a backslash before a quote' => ['mariadb', "'a\\\\''b'", "a\\'b"];
        yield 'MariaDB: a backslash at the end' => ['mariadb', "'a\\\\'", 'a\\'];
        yield 'MariaDB: an expression' => ['mariadb', 'current_timestamp()', 'current_timestamp()'];
        yield 'MariaDB: an expression of texts, which escapes a quote in its own way' => ['mariadb', "('a' <> 'it\\'s')", "('a' <> 'it\\'s')"];
    }

    #[DataProvider('defaults')]
    #[Test]
    public function aDefaultReadsTheSameOnEitherServer(string $vendor, ?string $reported, ?string $default): void
    {
        $answer = new CachedResult([[
            'COLUMN_NAME' => 'state',
            'DATA_TYPE' => 'varchar',
            'CHARACTER_MAXIMUM_LENGTH' => 20,
            'IS_NULLABLE' => 'YES',
            'COLUMN_DEFAULT' => $reported,
            'EXTRA' => '',
            'COLUMN_COMMENT' => '',
        ]]);
        $connection = new DefaultConnection(new ScriptedSession(result: $answer), new MySqlPlatform(new PlatformVersion($vendor, 10, 11)));

        $columns = (new MySqlSchemaInspector($connection))->listTableColumns('orders', 'shop');

        self::assertSame(['state' => $default], array_column($columns, 'default', 'name'));
    }

    /** MySQL 8 answers NULL for a part that is an expression; MariaDB has no such index. */
    #[Test]
    public function anExpressionKeepsItsPlaceInAnIndex(): void
    {
        $part = static fn(?string $column): array => ['INDEX_NAME' => 'orders_email', 'COLUMN_NAME' => $column, 'NON_UNIQUE' => 0];
        $answer = new CachedResult([$part('tenant'), $part(null), $part('id')]);
        $connection = new DefaultConnection(new ScriptedSession(result: $answer), new MySqlPlatform(new PlatformVersion('mysql', 8, 4)));

        [$index] = (new MySqlSchemaInspector($connection))->listTableIndexes('orders', 'shop');

        self::assertSame([['tenant', '', 'id'], true], [$index->columns, $index->unique]);
    }
}
