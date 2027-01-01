<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Type;

use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Contract\TypeConverter;

/**
 * Stores booleans as BOOLEAN on PostgreSQL and TINYINT(1) elsewhere,
 * written as 1 or 0 and read back as bool.
 *
 * Preconditions: a bool, a number, which is true unless it is 0, or one of
 * the words of PostgreSQL ("t", "false", "on") or ''. Every other value is
 * refused (6120), when it is written as when it is read. Bind it as
 * ParameterType::BOOLEAN for PostgreSQL.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $connection->executeStatement('UPDATE users SET active = ? WHERE id = ?', [(new BooleanType())->convertToDatabaseValue(true, $platform), 7], [ParameterType::BOOLEAN->value]);
 *
 * References: ADR-007; SPEC-001 §2.4.
 *
 * @see https://www.postgresql.org/docs/current/datatype-boolean.html
 *
 * @internal
 */
final readonly class BooleanType implements TypeConverter
{
    #[\Override]
    public function convertToDatabaseValue(mixed $value, Platform $platform): ?int
    {
        $truth = $this->convertToPhpValue($value, $platform); // the words that it reads

        return $truth === null ? null : (int) $truth;
    }

    #[\Override]
    public function convertToPhpValue(mixed $value, Platform $platform): ?bool
    {
        return match (true) {
            $value === null => null,
            is_float($value) => $value !== 0.0,
            is_string($value) && is_numeric($value) => (float) $value !== 0.0,
            default => ScalarValue::asBool($value, 'boolean'),
        };
    }

    /**
     * @param array<string, mixed> $column
     */
    #[\Override]
    public function getSqlDeclaration(array $column, Platform $platform): string
    {
        if ($platform->version->isPostgreSql()) {
            return 'BOOLEAN';
        }

        return 'TINYINT(1)';
    }
}
