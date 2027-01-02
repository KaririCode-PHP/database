<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Type;

use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Contract\TypeConverter;
use KaririCode\Database\Exception\UnreadableValueException;
use KaririCode\Database\Exception\UnwritableValueException;

/**
 * Stores exact decimals as NUMERIC(precision, scale) on PostgreSQL and
 * DECIMAL(precision, scale) elsewhere, and keeps them as strings in PHP,
 * so money never passes through a float.
 *
 * Preconditions: the value is a numeric string, or a scalar that converts
 * to one; another text is refused, as UnreadableValueException or
 * UnwritableValueException, except NaN and Infinity, which a NUMERIC of
 * PostgreSQL can hold. Precision defaults to 10 and scale to 2. SQLite has
 * no exact decimal storage and keeps the number as REAL.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     (new DecimalType())->getSqlDeclaration(['precision' => 12, 'scale' => 4], $platform);   // DECIMAL(12, 4)
 *
 * References: ADR-007; SPEC-001 §2.4.
 *
 * @see https://www.postgresql.org/docs/current/datatype-numeric.html#DATATYPE-NUMERIC-DECIMAL
 *
 * @internal
 */
final readonly class DecimalType implements TypeConverter
{
    /** What PostgreSQL writes in a numeric column without a scale, and reads. */
    private const string NOT_FINITE = '/\A(?:nan|[+-]?inf(?:inity)?)\z/i';

    #[\Override]
    public function convertToDatabaseValue(mixed $value, Platform $platform): ?string
    {
        return $value === null ? null : self::number($value) ?? throw UnwritableValueException::forType(get_debug_type($value), 'decimal');
    }

    #[\Override]
    public function convertToPhpValue(mixed $value, Platform $platform): ?string
    {
        return $value === null ? null : self::number($value) ?? throw UnreadableValueException::forType(get_debug_type($value), 'decimal');
    }

    private static function number(mixed $value): ?string
    {
        $text = ScalarValue::string($value);

        return $text !== null && preg_match(self::NOT_FINITE, $text) === 1 ? $text : ScalarValue::numericText($value);
    }

    /**
     * @param array<string, mixed> $column
     */
    #[\Override]
    public function getSqlDeclaration(array $column, Platform $platform): string
    {
        $precision = ScalarValue::columnSize($column['precision'] ?? 10);
        $scale = ScalarValue::columnSize($column['scale'] ?? 2);

        $typeName = $platform->version->isPostgreSql() ? 'NUMERIC' : 'DECIMAL';

        return "{$typeName}({$precision}, {$scale})";
    }
}
