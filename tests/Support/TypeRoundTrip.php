<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Support;

use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Enum\ParameterType;
use KaririCode\Database\Core\Type\ScalarValue;
use KaririCode\Database\Core\Type\TypeRegistry;
use KaririCode\Database\Exception\TypeConversionException;
use PHPUnit\Framework\Assert;

/**
 * Writes one value of each built-in type into a column declared by that
 * type for the platform, reads it back and compares: a wrong declaration,
 * a format the server rejects or one it returns differently fails here.
 */
trait TypeRoundTrip
{
    /** @return iterable<string, array{string, mixed}> */
    public static function builtInTypeSamples(): iterable
    {
        yield 'integer' => ['integer', 42];
        yield 'bigint' => ['bigint', '9007199254740993'];
        yield 'smallint' => ['smallint', 7];
        yield 'float' => ['float', 1.5];
        yield 'float of 17 digits' => ['float', 0.1 + 0.2];
        yield 'decimal' => ['decimal', '12.34'];
        yield 'string' => ['string', 'olá, mundo'];
        yield 'ascii_string' => ['ascii_string', 'abc-123'];
        yield 'text' => ['text', str_repeat('texto longo ', 500)];
        yield 'boolean true' => ['boolean', true];
        yield 'boolean false' => ['boolean', false];
        yield 'datetime' => ['datetime', new \DateTimeImmutable('2026-11-27 10:11:12')];
        yield 'datetimetz' => ['datetimetz', new \DateTimeImmutable('2026-11-27 10:11:12+02:00')];
        yield 'date' => ['date', new \DateTimeImmutable('2026-11-27')];
        yield 'time' => ['time', new \DateTimeImmutable('1970-01-01 10:11:12')];
        yield 'dateinterval' => ['dateinterval', new \DateInterval('P1Y2M3DT4H5M6S')];
        yield 'dateinterval with a part back' => ['dateinterval', \DateInterval::createFromDateString('1 month -2 days')];
        yield 'dateinterval between a day and one before it' => ['dateinterval', (new \DateTimeImmutable('2026-11-27'))->diff(new \DateTimeImmutable('2026-10-25'))];
        yield 'json' => ['json', ['a' => 1, 'b' => [true, null, 'ç']]];
        yield 'json with floats' => ['json', [1234567890123.45, 0.1 + 0.2, 19.9]];
        yield 'uuid' => ['uuid', '0190a5c4-7b7e-7cc1-9d3e-2f4b5a6c7d8e'];
        yield 'binary' => ['binary', "\x00\x01\xfe\xff"];
        yield 'blob' => ['blob', "\x00blob\xff" . str_repeat("\x7f", 300)];
    }

    /** @return iterable<string, array{float}> */
    public static function floats(): iterable
    {
        yield 'an amount of 15 digits' => [1234567890123.45];
        yield 'a sum that is not 0.3' => [0.1 + 0.2];
        yield 'a large number' => [1.0e25];
        yield 'a small number' => [-2.5e-7];
    }

    /** PDO leaves the text of a float to PHP, which keeps 14 digits of it by default. */
    private static function assertFloatKeepsItsDigits(Connection $connection, float $value): void
    {
        $connection->executeStatement('DROP TABLE IF EXISTS kc_types');
        $connection->executeStatement('CREATE TABLE kc_types (d DOUBLE PRECISION, n NUMERIC(50, 20))');

        [$row, $found] = PhpSettings::during(['precision' => '14'], static function () use ($connection, $value): array {
            $connection->insert('kc_types', ['d' => $value, 'n' => $value]);

            return [
                $connection->executeQuery('SELECT d, n FROM kc_types')->fetchNumeric(),
                $connection->executeQuery('SELECT COUNT(*) FROM kc_types WHERE d = ? AND n = ?', [$value, $value])->fetchOne(),
            ];
        });
        $connection->executeStatement('DROP TABLE kc_types');

        Assert::assertIsArray($row);
        Assert::assertSame([$value, $value], array_map(static fn(mixed $stored): float => ScalarValue::asFloat($stored, 'float'), $row));
        Assert::assertSame(1, ScalarValue::asInt($found, 'integer'));
    }

    private static function assertTypeRoundTrips(Connection $connection, Platform $platform, string $type, mixed $value): void
    {
        $converter = (new TypeRegistry())->get($type);
        $connection->executeStatement('DROP TABLE IF EXISTS kc_types');
        $connection->executeStatement('CREATE TABLE kc_types (v ' . $converter->getSqlDeclaration([], $platform) . ' NULL)');

        $connection->executeStatement(
            'INSERT INTO kc_types (v) VALUES (?)',
            [$converter->convertToDatabaseValue($value, $platform)],
            [self::bindingType($type)],
        );
        $read = $converter->convertToPhpValue($connection->executeQuery('SELECT v FROM kc_types')->fetchOne(), $platform);
        $connection->executeStatement('DROP TABLE kc_types');

        self::assertSameValue($value, $read);
    }

    /** @param string|bool|null $expected the date or time as text, another value as it is, or null for a refusal */
    protected static function assertRead(string|bool|null $expected, Connection $connection, string $expression, string $type): void
    {
        try {
            $read = (new TypeRegistry())->get($type)->convertToPhpValue($connection->executeQuery("SELECT {$expression}")->fetchOne(), $connection->platform);
        } catch (TypeConversionException $e) {
            Assert::assertSame([null, 6120], [$expected, $e->getCode()]);

            return;
        }

        Assert::assertSame($expected, $read instanceof \DateTimeImmutable ? $read->format('x-m-d H:i:s.u') : $read);
    }

    private static function bindingType(string $type): int
    {
        return match ($type) {
            'binary', 'blob' => ParameterType::BINARY->value,
            'boolean' => ParameterType::BOOLEAN->value,
            'integer', 'smallint' => ParameterType::INTEGER->value,
            default => ParameterType::STRING->value,
        };
    }

    private static function assertSameValue(mixed $expected, mixed $actual): void
    {
        if ($expected instanceof \DateInterval) {
            Assert::assertInstanceOf(\DateInterval::class, $actual);
            Assert::assertSame(
                [$expected->invert, $expected->y, $expected->m, $expected->d, $expected->h, $expected->i, $expected->s],
                [$actual->invert, $actual->y, $actual->m, $actual->d, $actual->h, $actual->i, $actual->s],
            );

            return;
        }

        if ($expected instanceof \DateTimeImmutable) {
            Assert::assertInstanceOf(\DateTimeImmutable::class, $actual);
            Assert::assertSame($expected->format('Y-m-d H:i:s P'), $actual->setTimezone($expected->getTimezone())->format('Y-m-d H:i:s P'));

            return;
        }


        Assert::assertSame($expected, $actual);
    }
}
