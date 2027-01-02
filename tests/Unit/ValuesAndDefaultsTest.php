<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Core\Cache\CachedResult;
use KaririCode\Database\Core\Cache\CacheProfile;
use KaririCode\Database\Core\Type\ScalarValue;
use KaririCode\Database\DsnParser;
use KaririCode\Database\Exception\ConfigurationException;
use KaririCode\Database\Exception\ConnectionFailedException;
use KaririCode\Database\Exception\ConnectionLostException;
use KaririCode\Database\Exception\CredentialsRejectedException;
use KaririCode\Database\Exception\TypeConversionException;
use KaririCode\Database\Tests\Support\PhpSettings;
use KaririCode\Database\ValueObject\ColumnMetadata;
use KaririCode\Database\ValueObject\ConnectionParams;
use KaririCode\Database\ValueObject\ForeignKeyMetadata;
use KaririCode\Database\ValueObject\IndexMetadata;
use KaririCode\Database\ValueObject\ResultRow;
use KaririCode\Database\ValueObject\TableMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pins scalar conversion, typed row access, cache keys and cached results,
 * the defaults of the value objects and the codes of the exceptions.
 */
#[CoversClass(ScalarValue::class)]
#[CoversClass(ResultRow::class)]
#[CoversClass(CacheProfile::class)]
#[CoversClass(CachedResult::class)]
#[CoversClass(ColumnMetadata::class)]
#[CoversClass(IndexMetadata::class)]
#[CoversClass(TableMetadata::class)]
#[CoversClass(ConnectionParams::class)]
#[CoversClass(ConnectionFailedException::class)]
#[CoversClass(ConnectionLostException::class)]
#[CoversClass(CredentialsRejectedException::class)]
#[CoversClass(DsnParser::class)]
final class ValuesAndDefaultsTest extends TestCase
{
    /** @return iterable<string, array{\Closure(): mixed, mixed}> */
    public static function conversions(): iterable
    {
        $stringable = new class implements \Stringable {
            public function __toString(): string
            {
                return 'from-stringable';
            }
        };

        yield 'float as string' => [static fn(): string => ScalarValue::asString(1.5, 'string'), '1.5'];
        yield 'stringable as string' => [static fn(): string => ScalarValue::asString($stringable, 'string'), 'from-stringable'];
        yield 'false as int' => [static fn(): int => ScalarValue::asInt(false, 'integer'), 0];
        yield 'true as int' => [static fn(): int => ScalarValue::asInt(true, 'integer'), 1];
        yield 'integral float as int' => [static fn(): int => ScalarValue::asInt(2.0, 'integer'), 2];
        yield 'float as float' => [static fn(): float => ScalarValue::asFloat(1.5, 'float'), 1.5];
        yield 'true as bool' => [static fn(): bool => ScalarValue::asBool(true, 'boolean'), true];
        yield 'false as bool' => [static fn(): bool => ScalarValue::asBool(false, 'boolean'), false];
        yield 'minus one as bool' => [static fn(): bool => ScalarValue::asBool(-1, 'boolean'), true];
        yield 'zero as bool' => [static fn(): bool => ScalarValue::asBool(0, 'boolean'), false];
        yield 'upper-case TRUE' => [static fn(): bool => ScalarValue::asBool('TRUE', 'boolean'), true];
        yield 'upper-case OFF' => [static fn(): bool => ScalarValue::asBool('OFF', 'boolean'), false];
        yield 'int key' => [static fn(): int|string => ScalarValue::asKey(5), 5];
        yield 'string key' => [static fn(): int|string => ScalarValue::asKey('k'), 'k'];
        yield 'float key' => [static fn(): int|string => ScalarValue::asKey(1.5), '1.5'];
        yield 'bool key' => [static fn(): int|string => ScalarValue::asKey(true), '1'];
    }

    #[DataProvider('conversions')]
    #[Test]
    public function convertsScalarsTheWayDriversReturnThem(\Closure $convert, mixed $expected): void
    {
        self::assertSame($expected, $convert());
    }

    #[Test]
    public function AFractionalFloatIsNotAnInt(): void
    {
        $this->expectException(TypeConversionException::class);

        ScalarValue::asInt(2.5, 'integer');
    }

    #[Test]
    public function rowsReadNullColumnsAsTheTypeDefault(): void
    {
        $row = new ResultRow(['n' => null, 'v' => '7', 'flag' => null]);

        self::assertSame(0, $row->int('n'));
        self::assertNull($row->nullableInt('n'));
        self::assertSame(7, $row->nullableInt('v'));
        self::assertFalse($row->bool('flag'));
    }

    #[Test]
    public function cacheProfileDefaultsAndKeyCoverTheSql(): void
    {
        $profile = new CacheProfile();

        self::assertSame(0, $profile->ttl);
        self::assertNotSame(
            $profile->generateCacheKey('SELECT 1', [], []),
            $profile->generateCacheKey('SELECT 2', [], []),
        );
        self::assertSame('fixed', (new CacheProfile(key: 'fixed'))->generateCacheKey('SELECT 1', [], []));
    }

    /** A store that speaks a line protocol, such as memcached, reads a line break in a key as a new command. */
    #[Test]
    public function theDefaultCacheKeyIsHexadecimalWhateverTheQueryHolds(): void
    {
        $key = (new CacheProfile())->generateCacheKey("SELECT ?\r\nflush_all\r\n", ["\r\nset x 0 0 1\r\n", "\0\xff"], []);

        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $key);
    }

    /** serialize() writes the digits of the setting "serialize_precision"; all of them are bound. */
    #[Test]
    public function theDefaultCacheKeyTellsTwoFloatsApartWhateverTheSettings(): void
    {
        $key = static fn(float|string $value): string => (new CacheProfile())->generateCacheKey('SELECT ?', [$value], []);
        $short = static fn(float|string $value): string => PhpSettings::during(['serialize_precision' => '14'], static fn(): string => $key($value));

        self::assertNotSame($short(1234567890123.4), $short(1234567890123.45));
        self::assertSame($key(1234567890123.45), $short(1234567890123.45));
        self::assertNotSame($short('0.5'), $short(0.5));
    }

    #[Test]
    public function cachedResultReturnsOnlyTheRowsNotYetFetched(): void
    {
        $result = new CachedResult([['id' => 1], ['id' => 2], ['id' => 3]]);

        self::assertSame(['id' => 1], $result->fetchAssociative());
        self::assertSame([['id' => 2], ['id' => 3]], $result->fetchAllAssociative());
        self::assertSame([], $result->fetchAllAssociative());
    }

    #[Test]
    public function valueObjectsDefaultToFalseFlagsAndTheMySqlPort(): void
    {
        $column = new ColumnMetadata('id', 'INTEGER');
        $index = new IndexMetadata('idx', ['id']);

        self::assertFalse($column->nullable);
        self::assertFalse($column->autoIncrement);
        self::assertFalse($index->unique);
        self::assertFalse($index->primary);
        self::assertSame(3306, (new ConnectionParams(driver: 'pdo_mysql'))->port);
    }

    #[Test]
    public function aTableHasOnlyWhatItWasGiven(): void
    {
        $columns = [new ColumnMetadata('id', 'INTEGER'), new ColumnMetadata('user_id', 'INTEGER')];
        $indexes = [new IndexMetadata('orders_pk', ['id'])];
        $foreignKeys = [new ForeignKeyMetadata(name: 'orders_user', localColumns: ['user_id'], foreignTable: 'users', foreignColumns: ['id'])];
        $bare = new TableMetadata('orders', $columns);
        $full = new TableMetadata(name: 'orders', columns: $columns, indexes: $indexes, foreignKeys: $foreignKeys, comment: 'one row per order');

        self::assertSame(['orders', $columns, [], [], null], [$bare->name, $bare->columns, $bare->indexes, $bare->foreignKeys, $bare->comment]);
        self::assertSame([$indexes, $foreignKeys, 'one row per order'], [$full->indexes, $full->foreignKeys, $full->comment]);
    }

    #[Test]
    public function theParametersNameNoDefaultAccount(): void
    {
        $params = new ConnectionParams(driver: 'pdo_mysql');

        self::assertSame(['', ''], [$params->username, $params->password]);
    }

    /** @return iterable<string, array{\Closure(\Throwable): \Throwable, int}> */
    public static function factories(): iterable
    {
        yield 'connection failed' => [static fn(\Throwable $p): \Throwable => ConnectionFailedException::toServer($p), 6010];
        yield 'connection lost' => [static fn(\Throwable $p): \Throwable => ConnectionLostException::toServer($p), 6011];
        yield 'credentials rejected' => [static fn(\Throwable $p): \Throwable => CredentialsRejectedException::byServer($p), 6012];
    }

    /** @param \Closure(\Throwable): \Throwable $factory */
    #[DataProvider('factories')]
    #[Test]
    public function exceptionsCarryTheirCodeTagAndCause(\Closure $factory, int $code): void
    {
        $cause = new \RuntimeException('driver detail');
        $exception = $factory($cause);

        self::assertSame($code, $exception->getCode());
        self::assertStringStartsWith("[DB_{$code}] ", $exception->getMessage());
        self::assertSame($cause, $exception->getPrevious());
    }

    #[Test]
    public function ADsnWithoutSchemeIsInvalid(): void
    {
        try {
            (new DsnParser())->parse('//db.example/shop');
            self::fail('expected an invalid DSN');
        } catch (ConfigurationException $e) {
            self::assertSame(6016, $e->getCode());
        }
    }

    #[Test]
    public function theSchemeIsCaseInsensitive(): void
    {
        self::assertSame('pdo_mysql', (new DsnParser())->parse('MySQL://app@db.example/shop')->driver);
    }
}
