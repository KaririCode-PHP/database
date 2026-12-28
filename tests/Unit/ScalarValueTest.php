<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Exception\TypeConversionException;
use KaririCode\Database\Core\Type\ScalarValue;
use KaririCode\Database\Tests\Support\PhpSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Strict conversion: what a driver can return passes; anything else fails without echoing the value. */
final class ScalarValueTest extends TestCase
{
    /** @return iterable<string, array{\Closure(): mixed, mixed}> */
    public static function accepted(): iterable
    {
        yield 'int de int' => [static fn(): mixed => ScalarValue::asInt(5, 'x'), 5];
        yield 'int de string' => [static fn(): mixed => ScalarValue::asInt(' -7 ', 'x'), -7];
        yield 'int de float inteiro' => [static fn(): mixed => ScalarValue::asInt(3.0, 'x'), 3];
        yield 'int de bool' => [static fn(): mixed => ScalarValue::asInt(true, 'x'), 1];
        yield 'the largest int as text' => [static fn(): mixed => ScalarValue::asInt('9223372036854775807', 'x'), PHP_INT_MAX];
        yield 'the smallest int as text' => [static fn(): mixed => ScalarValue::asInt('-9223372036854775808', 'x'), PHP_INT_MIN];
        yield 'an int with a sign and leading zeros' => [static fn(): mixed => ScalarValue::asInt('+007', 'x'), 7];
        yield 'the smallest int as a float' => [static fn(): mixed => ScalarValue::asInt(-2.0 ** 63, 'x'), PHP_INT_MIN];
        yield 'the largest float below 2^63' => [static fn(): mixed => ScalarValue::asInt(9223372036854774784.0, 'x'), 9223372036854774784];
        yield 'float de string' => [static fn(): mixed => ScalarValue::asFloat('3.25', 'x'), 3.25];
        yield 'float em notacao cientifica' => [static fn(): mixed => ScalarValue::asFloat('1e3', 'x'), 1000.0];
        yield 'float de int' => [static fn(): mixed => ScalarValue::asFloat(2, 'x'), 2.0];
        yield 'bool t do PostgreSQL' => [static fn(): mixed => ScalarValue::asBool('t', 'x'), true];
        yield 'bool 0 do MySQL' => [static fn(): mixed => ScalarValue::asBool('0', 'x'), false];
        yield 'bool de int' => [static fn(): mixed => ScalarValue::asBool(1, 'x'), true];
        yield 'string de int' => [static fn(): mixed => ScalarValue::asString(12, 'x'), '12'];
        yield 'string de bool' => [static fn(): mixed => ScalarValue::asString(false, 'x'), '0'];
    }

    /** @return iterable<string, array{float, string}> */
    public static function floats(): iterable
    {
        yield 'an amount of 15 digits' => [1234567890123.45, '1234567890123.45'];
        yield 'a sum that is not 0.3' => [0.1 + 0.2, '0.30000000000000004'];
        yield 'a third' => [1 / 3, '0.3333333333333333'];
        yield 'an amount with few digits' => [19.9, '19.9'];
        yield 'a whole number' => [5.0, '5'];
        yield 'a whole number of 16 digits' => [1.0e15, '1000000000000000'];
        yield 'zero below zero' => [-0.0, '-0'];
        yield 'a large number' => [1.0e25, '1.0E+25'];
        yield 'a small number' => [-2.5e-7, '-2.5E-7'];
        yield 'the largest float' => [PHP_FLOAT_MAX, '1.7976931348623157E+308'];
        yield 'infinity' => [INF, 'INF'];
        yield 'infinity below zero' => [-INF, '-INF'];
        yield 'not a number' => [NAN, 'NAN'];
    }

    /** @return iterable<string, array{\Closure(): mixed}> */
    public static function rejected(): iterable
    {
        yield 'int de texto' => [static fn(): mixed => ScalarValue::asInt('s3cr3t', 'x')];
        yield 'int de decimal em string' => [static fn(): mixed => ScalarValue::asInt('12.5', 'x')];
        yield 'int de float fracionario' => [static fn(): mixed => ScalarValue::asInt(3.5, 'x')];
        yield 'an int above the range, as text' => [static fn(): mixed => ScalarValue::asInt('9223372036854775808', 'x')];
        yield 'an int below the range, as text' => [static fn(): mixed => ScalarValue::asInt('-9223372036854775809', 'x')];
        yield 'the largest BIGINT UNSIGNED of MySQL' => [static fn(): mixed => ScalarValue::asInt('18446744073709551615', 'x')];
        yield 'a float of 2^63' => [static fn(): mixed => ScalarValue::asInt(2.0 ** 63, 'x')];
        yield 'a float below the range' => [static fn(): mixed => ScalarValue::asInt(-1.0e19, 'x')];
        yield 'an infinite float' => [static fn(): mixed => ScalarValue::asInt(INF, 'x')];
        yield 'an int in scientific notation' => [static fn(): mixed => ScalarValue::asInt('1e3', 'x')];
        yield 'float de texto' => [static fn(): mixed => ScalarValue::asFloat('s3cr3t', 'x')];
        yield 'bool ambiguo' => [static fn(): mixed => ScalarValue::asBool('s3cr3t', 'x')];
        yield 'bool de float' => [static fn(): mixed => ScalarValue::asBool(2.5, 'x')];
        yield 'string de array' => [static fn(): mixed => ScalarValue::asString(['s3cr3t'], 'x')];
        yield 'string de null' => [static fn(): mixed => ScalarValue::asString(null, 'x')];
    }

    #[DataProvider('accepted')]
    #[Test]
    public function acceptsWhatDriversReturn(\Closure $convert, mixed $expected): void
    {
        self::assertSame($expected, $convert());
    }

    /** A cast of PHP writes the digits of "precision", 14 by default, and json_encode() those of "serialize_precision". */
    #[DataProvider('floats')]
    #[Test]
    public function theTextOfAFloatHasAllItsDigitsWhateverTheSettings(float $value, string $text): void
    {
        foreach (['14', '5', '17', '-1'] as $digits) {
            $written = PhpSettings::during(
                ['precision' => $digits, 'serialize_precision' => $digits],
                static fn(): array => [ScalarValue::asString($value, 'x'), ScalarValue::asKey($value)],
            );

            self::assertSame([$text, $text], $written, "with a precision of {$digits}");
        }
    }

    #[DataProvider('rejected')]
    #[Group('fail-closed')]
    #[Test]
    public function rejectsWithoutEchoingTheValue(\Closure $convert): void
    {
        try {
            $convert();
            self::fail('esperava TypeConversionException');
        } catch (TypeConversionException $e) {
            self::assertSame(6120, $e->getCode());
            self::assertStringNotContainsString('s3cr3t', $e->getMessage());
        }
    }
}
