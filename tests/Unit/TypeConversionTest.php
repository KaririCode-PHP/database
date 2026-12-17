<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Exception\TypeConversionException;
use KaririCode\Database\Tests\Support\Sqlite;
use KaririCode\Database\Core\Type\BooleanType;
use KaririCode\Database\Core\Type\FloatType;
use KaririCode\Database\Core\Type\IntegerType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Since 4.4.0 the types no longer coerce garbage to 0 ((int) 'abc'); they fail with 6120. */
final class TypeConversionTest extends TestCase
{
    #[Test]
    public function validValuesConvert(): void
    {
        $platform = Sqlite::connection()->platform;
        self::assertSame(42, (new IntegerType())->convertToPhpValue('42', $platform));
        self::assertSame(2.5, (new FloatType())->convertToPhpValue('2.5', $platform));
        self::assertTrue((new BooleanType())->convertToPhpValue('1', $platform));
        self::assertNull((new IntegerType())->convertToPhpValue(null, $platform));
    }

    #[Test]
    public function garbageNoLongerBecomesZero(): void
    {
        $platform = Sqlite::connection()->platform;
        foreach ([new IntegerType(), new FloatType()] as $type) {
            try {
                $type->convertToPhpValue('abc', $platform);
                self::fail($type::class . ': esperava TypeConversionException');
            } catch (TypeConversionException $e) {
                self::assertSame(6120, $e->getCode());
            }
        }
    }
}
