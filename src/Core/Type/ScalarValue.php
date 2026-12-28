<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Type;

use KaririCode\Database\Exception\TypeConversionException;

/**
 * Single point where loosely typed values (driver results, cache entries,
 * catalog rows) become PHP scalars. A value that cannot be represented
 * fails with TypeConversionException instead of being silently coerced
 * ((int) 'abc' used to become 0, and a BIGINT UNSIGNED above PHP_INT_MAX
 * became PHP_INT_MAX), and a float becomes a text with all its digits.
 *
 * Preconditions: $dbType names the target type for the error message.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $length = ScalarValue::asInt($row['CHARACTER_MAXIMUM_LENGTH'], 'integer');
 *
 * References: Spec V4.3.3 §8.4 (failures as a contract family, Runtime);
 * ADR-007.
 *
 * @see https://www.php.net/manual/en/language.types.type-juggling.php
 * @since 4.3.0
 *
 * @internal
 */
final class ScalarValue
{
    private function __construct() {}

    public static function asString(mixed $value, string $dbType): string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value) => (string) $value,
            is_float($value) => self::floatText($value),
            is_bool($value) => $value ? '1' : '0',
            $value instanceof \Stringable => (string) $value,
            default => throw TypeConversionException::conversionFailed(phpType: get_debug_type($value), dbType: $dbType),
        };
    }

    /**
     * The shortest text that gives the same float back. A cast keeps the digits of the setting "precision", 14 by
     * default, and json_encode() those of "serialize_precision". INF and NAN are written as a cast writes them.
     */
    public static function floatText(float $value): string
    {
        return match (true) {
            is_finite($value) => sprintf('%.*H', -1, $value),
            // PHP 8.5 warns of a cast.
            is_nan($value) => 'NAN',
            default => (string) $value,
        };
    }

    public static function asInt(mixed $value, string $dbType): int
    {
        return match (true) {
            is_int($value) => $value,
            is_bool($value) => $value ? 1 : 0,
            // As a float PHP_INT_MAX is 2^63, the first value that no longer fits: a cast wraps around from there.
            is_float($value) && floor($value) === $value && $value >= PHP_INT_MIN && $value < PHP_INT_MAX => (int) $value,
            // "+" gives an int only for an integer in range: PHP reads a longer one as a float, where a cast saturates.
            is_string($value) && is_numeric($value) && is_int(+$value) => (int) $value,
            default => throw TypeConversionException::conversionFailed(phpType: get_debug_type($value), dbType: $dbType),
        };
    }

    public static function asFloat(mixed $value, string $dbType): float
    {
        return match (true) {
            is_float($value) => $value,
            is_int($value) => (float) $value,
            is_string($value) && is_numeric($value) && is_finite((float) $value) => (float) $value,
            default => throw TypeConversionException::conversionFailed(phpType: get_debug_type($value), dbType: $dbType),
        };
    }

    /** The text of a number, for the types that keep every digit. */
    public static function asNumericText(mixed $value, string $dbType): string
    {
        $text = self::asString($value, $dbType);

        return is_numeric($text) ? $text : throw TypeConversionException::conversionFailed(phpType: get_debug_type($value), dbType: $dbType);
    }

    public static function asBool(mixed $value, string $dbType): bool
    {
        return match (true) {
            is_bool($value) => $value,
            is_int($value) => $value !== 0,
            is_string($value) && in_array(strtolower($value), ['1', 't', 'true', 'y', 'yes', 'on'], true) => true,
            is_string($value) && in_array(strtolower($value), ['0', 'f', 'false', 'n', 'no', 'off', ''], true) => false,
            default => throw TypeConversionException::conversionFailed(phpType: get_debug_type($value), dbType: $dbType),
        };
    }

    /** A value usable as an array key; other scalars become their string form. */
    public static function asKey(mixed $value): int|string
    {
        return is_int($value) || is_string($value) ? $value : self::asString($value, 'key');
    }
}
