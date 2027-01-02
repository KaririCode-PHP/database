<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Contract\TypeConverter;
use KaririCode\Database\Core\Platform\MySqlPlatform;
use KaririCode\Database\Core\Platform\PostgreSqlPlatform;
use KaririCode\Database\Core\Platform\SqlitePlatform;
use KaririCode\Database\Core\Type\AsciiStringType;
use KaririCode\Database\Core\Type\BigIntType;
use KaririCode\Database\Core\Type\BinaryType;
use KaririCode\Database\Core\Type\BlobType;
use KaririCode\Database\Core\Type\BooleanType;
use KaririCode\Database\Core\Type\DateIntervalType;
use KaririCode\Database\Core\Type\DateTimeType;
use KaririCode\Database\Core\Type\DateTimeTzType;
use KaririCode\Database\Core\Type\DateType;
use KaririCode\Database\Core\Type\DecimalType;
use KaririCode\Database\Core\Type\FloatType;
use KaririCode\Database\Core\Type\IntegerType;
use KaririCode\Database\Core\Type\JsonType;
use KaririCode\Database\Core\Type\SmallIntType;
use KaririCode\Database\Core\Type\StringType;
use KaririCode\Database\Core\Type\TextType;
use KaririCode\Database\Core\Type\TimeType;
use KaririCode\Database\Core\Type\TypeRegistry;
use KaririCode\Database\Core\Type\UuidType;
use KaririCode\Database\Exception\ConfigurationException;
use KaririCode\Database\Exception\UnwritableValueException;
use KaririCode\Database\ValueObject\PlatformVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * ADR-007; SPEC-001 §2.4: the 18 built-in types with the column that each
 * one declares, and the types that an application adds. What they read and
 * refuse is in TypeConversionTest.
 */
#[CoversClass(TypeRegistry::class)]
#[CoversClass(AsciiStringType::class)]
#[CoversClass(BigIntType::class)]
#[CoversClass(BinaryType::class)]
#[CoversClass(BlobType::class)]
#[CoversClass(BooleanType::class)]
#[CoversClass(DateIntervalType::class)]
#[CoversClass(DateTimeType::class)]
#[CoversClass(DateTimeTzType::class)]
#[CoversClass(DateType::class)]
#[CoversClass(DecimalType::class)]
#[CoversClass(FloatType::class)]
#[CoversClass(IntegerType::class)]
#[CoversClass(JsonType::class)]
#[CoversClass(SmallIntType::class)]
#[CoversClass(StringType::class)]
#[CoversClass(TextType::class)]
#[CoversClass(TimeType::class)]
#[CoversClass(UuidType::class)]
final class TypeRegistryTest extends TestCase
{
    private const array BUILT_IN = [
        'ascii_string', 'bigint', 'binary', 'blob', 'boolean', 'date', 'dateinterval', 'datetime', 'datetimetz',
        'decimal', 'float', 'integer', 'json', 'smallint', 'string', 'text', 'time', 'uuid',
    ];

    #[Test]
    public function theRegistryHoldsTheTypesOfTheSpecification(): void
    {
        $types = new TypeRegistry();
        $names = array_keys($types->all());
        sort($names);

        self::assertSame(self::BUILT_IN, $names);
        self::assertSame([true, false, false], [$types->has('uuid'), $types->has('UUID'), $types->has('money')]);
        self::assertSame($types->all()['uuid'], $types->get('uuid'));
    }

    #[TestWith(['money'])]
    #[TestWith(['Integer'])]
    #[TestWith([''])]
    #[Group('fail-closed')]
    #[Test]
    public function anUnknownTypeIsAFaultOfTheSetup(string $name): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(6121);

        (new TypeRegistry())->get($name);
    }

    #[Test]
    public function anApplicationAddsItsOwnTypes(): void
    {
        $types = new TypeRegistry();
        $money = self::cents();

        $types->register('money', $money);

        self::assertTrue($types->has('money'));
        self::assertSame($money, $types->get('money'));
        self::assertSame(['money'], array_values(array_diff(array_keys($types->all()), self::BUILT_IN)));
        self::assertCount(count(self::BUILT_IN) + 1, $types->all());
        self::assertFalse((new TypeRegistry())->has('money'), 'another registry keeps its own types');
    }

    #[Test]
    public function aTypeOfTheSameNameReplacesTheBuiltInOne(): void
    {
        $types = new TypeRegistry();

        $types->register('decimal', self::cents());

        self::assertSame(1999, $types->get('decimal')->convertToDatabaseValue('19.99', self::postgreSql()));
        self::assertSame('19.99', (new TypeRegistry())->get('decimal')->convertToDatabaseValue('19.99', self::postgreSql()));
        self::assertCount(count(self::BUILT_IN), $types->all());
    }

    /** @return iterable<string, array{string}> */
    public static function builtInTypes(): iterable
    {
        foreach (self::BUILT_IN as $type) {
            yield $type => [$type];
        }
    }

    /** NULL is the absence of a value of any type, so it is neither converted nor refused. */
    #[DataProvider('builtInTypes')]
    #[Test]
    public function nullStaysNullInBothDirections(string $type): void
    {
        $converter = (new TypeRegistry())->get($type);

        foreach (self::platforms() as $platform) {
            self::assertNull($converter->convertToDatabaseValue(null, $platform));
            self::assertNull($converter->convertToPhpValue(null, $platform));
        }
    }

    /** @return iterable<string, array{string, mixed, mixed}> a type, a value, and what the driver gets for it */
    public static function writtenValues(): iterable
    {
        foreach (['string', 'text', 'ascii_string', 'uuid'] as $type) {
            yield $type => [$type, 7, '7'];
        }

        yield 'integer' => ['integer', '7', 7];
        yield 'smallint' => ['smallint', '7', 7];
        yield 'float' => ['float', '1.5', 1.5];
    }

    #[DataProvider('writtenValues')]
    #[Group('fail-closed')]
    #[Test]
    public function aValueIsWrittenInTheFormOfItsTypeOrRefused(string $type, mixed $value, mixed $written): void
    {
        $converter = (new TypeRegistry())->get($type);

        self::assertSame($written, $converter->convertToDatabaseValue($value, self::postgreSql()));

        try {
            $converter->convertToDatabaseValue(['a', 'list'], self::postgreSql());
            self::fail('a list was written');
        } catch (UnwritableValueException $e) {
            self::assertSame(['array', $type], [$e->phpType, $e->dbType]);
        }
    }

    /** @return iterable<string, array{string, array<string, mixed>, string, string, string}> type, options of the column, and its declaration on PostgreSQL, on MySQL and MariaDB, and on SQLite */
    public static function declarations(): iterable
    {
        yield 'integer' => ['integer', [], 'INT', 'INT', 'INT'];
        yield 'bigint' => ['bigint', [], 'BIGINT', 'BIGINT', 'BIGINT'];
        yield 'smallint' => ['smallint', [], 'SMALLINT', 'SMALLINT', 'SMALLINT'];
        yield 'float' => ['float', [], 'DOUBLE PRECISION', 'DOUBLE', 'DOUBLE'];
        yield 'decimal' => ['decimal', [], 'NUMERIC(10, 2)', 'DECIMAL(10, 2)', 'DECIMAL(10, 2)'];
        yield 'decimal with four places' => ['decimal', ['precision' => 12, 'scale' => 4], 'NUMERIC(12, 4)', 'DECIMAL(12, 4)', 'DECIMAL(12, 4)'];
        yield 'decimal without places' => ['decimal', ['scale' => 0], 'NUMERIC(10, 0)', 'DECIMAL(10, 0)', 'DECIMAL(10, 0)'];
        yield 'string' => ['string', [], 'VARCHAR(255)', 'VARCHAR(255)', 'TEXT'];
        yield 'string of 120' => ['string', ['length' => 120], 'VARCHAR(120)', 'VARCHAR(120)', 'TEXT'];
        yield 'ascii_string' => ['ascii_string', [], 'VARCHAR(255)', 'VARCHAR(255)', 'VARCHAR(255)'];
        yield 'ascii_string of 3' => ['ascii_string', ['length' => 3], 'VARCHAR(3)', 'VARCHAR(3)', 'VARCHAR(3)'];
        yield 'text' => ['text', [], 'TEXT', 'LONGTEXT', 'TEXT'];
        yield 'boolean' => ['boolean', [], 'BOOLEAN', 'TINYINT(1)', 'TINYINT(1)'];
        yield 'datetime' => ['datetime', [], 'TIMESTAMP WITHOUT TIME ZONE', 'DATETIME', 'TEXT'];
        yield 'datetimetz' => ['datetimetz', [], 'TIMESTAMP WITH TIME ZONE', 'DATETIME', 'TEXT'];
        yield 'date' => ['date', [], 'DATE', 'DATE', 'TEXT'];
        yield 'time' => ['time', [], 'TIME', 'TIME', 'TEXT'];
        yield 'dateinterval' => ['dateinterval', [], 'VARCHAR(255)', 'VARCHAR(255)', 'VARCHAR(255)'];
        yield 'json' => ['json', [], 'JSONB', 'JSON', 'TEXT'];
        yield 'uuid' => ['uuid', [], 'UUID', 'CHAR(36)', 'CHAR(36)'];
        yield 'binary' => ['binary', [], 'BYTEA', 'VARBINARY(255)', 'BLOB'];
        yield 'binary of 16' => ['binary', ['length' => 16], 'BYTEA', 'VARBINARY(16)', 'BLOB'];
        yield 'blob' => ['blob', [], 'BYTEA', 'LONGBLOB', 'BLOB'];
    }

    /** @param array<string, mixed> $column */
    #[DataProvider('declarations')]
    #[Test]
    public function eachTypeDeclaresTheColumnThatHoldsIt(string $type, array $column, string $postgreSql, string $mySql, string $sqlite): void
    {
        $converter = (new TypeRegistry())->get($type);

        self::assertSame(
            ['PostgreSQL' => $postgreSql, 'MySQL' => $mySql, 'MariaDB' => $mySql, 'SQLite' => $sqlite],
            array_map(static fn(Platform $platform): string => $converter->getSqlDeclaration($column, $platform), self::platforms()),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function numbersOfAColumn(): iterable
    {
        yield 'the length of a string' => ['string', 'length'];
        yield 'the length of an ascii_string' => ['ascii_string', 'length'];
        yield 'the length of a binary' => ['binary', 'length'];
        yield 'the precision of a decimal' => ['decimal', 'precision'];
        yield 'the scale of a decimal' => ['decimal', 'scale'];
    }

    /** The declaration goes into the DDL as it is, so a text there would be SQL. */
    #[DataProvider('numbersOfAColumn')]
    #[Group('fail-closed')]
    #[Test]
    public function aSizeThatIsNoNumberIsNotWrittenIntoTheDeclaration(string $type, string $option): void
    {
        $this->expectExceptionObject(UnwritableValueException::forType(phpType: 'string', dbType: 'integer'));

        (new TypeRegistry())->get($type)->getSqlDeclaration([$option => '1); DROP TABLE users; --'], self::postgreSql());
    }

    /** @return array<string, Platform> */
    private static function platforms(): array
    {
        return [
            'PostgreSQL' => self::postgreSql(),
            'MySQL' => new MySqlPlatform(new PlatformVersion('mysql', 8, 4)),
            'MariaDB' => new MySqlPlatform(new PlatformVersion('mariadb', 10, 11)),
            'SQLite' => new SqlitePlatform(new PlatformVersion('sqlite', 3, 45)),
        ];
    }

    private static function postgreSql(): Platform
    {
        return new PostgreSqlPlatform(new PlatformVersion('postgresql', 16));
    }

    /** An amount kept as a whole number of cents. */
    private static function cents(): TypeConverter
    {
        return new class implements TypeConverter {
            #[\Override]
            public function convertToDatabaseValue(mixed $value, Platform $platform): ?int
            {
                return is_numeric($value) ? (int) round((float) $value * 100) : null;
            }

            #[\Override]
            public function convertToPhpValue(mixed $value, Platform $platform): ?string
            {
                return is_numeric($value) ? number_format((float) $value / 100, 2, '.', '') : null;
            }

            #[\Override]
            public function getSqlDeclaration(array $column, Platform $platform): string
            {
                return 'BIGINT';
            }
        };
    }
}
